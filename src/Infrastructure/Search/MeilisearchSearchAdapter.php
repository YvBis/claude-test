<?php

declare(strict_types=1);

namespace App\Infrastructure\Search;

use App\Application\Search\CollectionDocument;
use App\Application\Search\CollectionSearchHit;
use App\Application\Search\ItemDocument;
use App\Application\Search\ItemSearchHit;
use App\Application\Search\SearchIndexerInterface;
use App\Application\Search\SearchReaderInterface;
use App\Domain\Collection\ValueObject\CollectionId;
use App\Domain\Item\ValueObject\ItemId;
use Meilisearch\Client;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * Meilisearch implementation of the indexing port AND the reading port: one
 * engine, two contracts. Write methods fail open and silent (see below);
 * search methods must NOT catch — a dead engine surfaces as an error.
 *
 * Fail-open lives here, not in the interface: an engine outage must not break
 * item or collection writes, but that is a Meilisearch-deployment property, and
 * putting it in the port would silently impose it on any future implementation.
 * The failure is logged — fail-open must not be silent.
 *
 * What is caught, precisely: `Meilisearch\Exceptions\ExceptionInterface` covers
 * API-level errors, and PSR-18 `ClientExceptionInterface` covers transport
 * failures (Psr18Client wraps its own transport errors into a PSR-18 network
 * exception). `\Throwable` is deliberately NOT caught — a programming error
 * (a bad argument, a type error) must surface, or 6.5's bulk command would
 * report success while doing nothing.
 *
 * `addDocuments`/`deleteDocument` enqueue an engine task and return
 * immediately. "Synchronous" in ADR-0001 means "from the PHP process, with no
 * broker", not "awaits task completion": the engine serializes tasks, so a
 * delete followed by a re-add is ordered without `waitForTask`. Waiting here
 * would put engine latency in the request path for no benefit.
 *
 * The constructor performs no I/O, so building this service at container
 * compile time is safe (see 6.1: the diagnostics gate boots without the engine).
 */
final readonly class MeilisearchSearchAdapter implements SearchIndexerInterface, SearchReaderInterface
{
    /**
     * Provisioning waits for an engine task, so the budget is generous: it runs
     * from the console and from CI, never in a request path.
     */
    private const int PROVISION_TIMEOUT_MS = 30000;

    public function __construct(
        private Client $client,
        private LoggerInterface $logger,
        private string $itemsIndex = 'items',
        private string $collectionsIndex = 'collections',
        private ?WriteCircuitBreaker $circuitBreaker = null,
    ) {
    }

    public function indexItem(ItemDocument $document): void
    {
        $this->write(fn () => $this->client->index($this->itemsIndex)->addDocuments([$document->toArray()], 'id'));
    }

    /** Indexes many item documents in one engine call; an empty list is a no-op. */
    public function indexItems(array $documents): void
    {
        if ([] === $documents) {
            return;
        }

        $payload = \array_map(static fn (ItemDocument $document): array => $document->toArray(), $documents);

        $this->write(fn () => $this->client->index($this->itemsIndex)->addDocuments($payload, 'id'));
    }

    public function removeItem(ItemId $id): void
    {
        $this->write(fn () => $this->client->index($this->itemsIndex)->deleteDocument($id->toString()));
    }

    /**
     * The vendor's `deleteDocuments()` takes a plain list and performs no
     * per-element validation, unlike `deleteDocument()`. Passing value objects
     * would serialise to `[{}, {}]`, which the engine accepts with 202 and then
     * fails the task asynchronously — invisible to `write()`, so the deletion
     * would silently do nothing. Hence the explicit `toString()` mapping.
     *
     * An empty list is a no-op: the vendor would post `[]`, and an empty
     * delete-batch is not a contract worth depending on.
     */
    public function removeItems(array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->write(fn () => $this->client->index($this->itemsIndex)->deleteDocuments(
            \array_map(static fn (ItemId $id): string => $id->toString(), $ids),
        ));
    }

    public function indexCollection(CollectionDocument $document): void
    {
        $this->write(fn () => $this->client->index($this->collectionsIndex)->addDocuments([$document->toArray()], 'id'));
    }

    public function removeCollection(CollectionId $id): void
    {
        $this->write(fn () => $this->client->index($this->collectionsIndex)->deleteDocument($id->toString()));
    }

    /**
     * Same id-mapping and empty-list rationale as {@see self::removeItems()}.
     *
     * @param list<CollectionId> $ids
     */
    public function removeCollections(array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->write(fn () => $this->client->index($this->collectionsIndex)->deleteDocuments(
            \array_map(static fn (CollectionId $id): string => $id->toString(), $ids),
        ));
    }

    /**
     * @param array<string, string|array<string>> $filter
     *
     * @return list<ItemSearchHit>
     */
    #[\Override]
    public function searchItems(string $query, array $filter, int $limit, int $offset): array
    {
        $hits = $this->client->index($this->itemsIndex)->search($query, [
            'filter' => $this->buildFilter($filter, ['owner_id', 'collection_id', 'tags']),
            'limit' => $limit,
            'offset' => $offset,
        ])->getHits();

        return \array_map(ItemSearchHit::fromArray(...), $hits);
    }

    /**
     * @param array<string, string|array<string>> $filter
     *
     * @return list<CollectionSearchHit>
     */
    #[\Override]
    public function searchCollections(string $query, array $filter, int $limit, int $offset): array
    {
        $hits = $this->client->index($this->collectionsIndex)->search($query, [
            'filter' => $this->buildFilter($filter, ['owner_id', 'theme']),
            'limit' => $limit,
            'offset' => $offset,
        ])->getHits();

        return \array_map(CollectionSearchHit::fromArray(...), $hits);
    }

    /**
     * Translates the port filter map into a Meilisearch filter expression.
     * Unknown keys are dropped (the port documents the supported ones);
     * `tags` uses AND semantics like the item list endpoint. Values are
     * escaped, not stripped: inside a quoted Meilisearch value a backslash
     * escapes the next char, so stripping quotes alone leaves `foo\` able to
     * swallow the closing quote and turn a valid-string tag into an engine
     * 400 (surfaced as 500). Deliberately no catch anywhere on this path: a
     * dead engine must surface as an error.
     *
     * @param array<string, string|array<string>> $filter
     * @param array<string>                       $allowed
     */
    private function buildFilter(array $filter, array $allowed): ?string
    {
        $parts = [];

        foreach ($allowed as $key) {
            $value = $filter[$key] ?? null;

            if (\is_string($value) && '' !== $value) {
                $parts[] = \sprintf('%s = "%s"', $key, \addcslashes($value, '\\"'));
            } elseif (\is_array($value) && [] !== $value) {
                foreach (\array_values($value) as $tag) {
                    $parts[] = \sprintf('%s = "%s"', $key, \addcslashes((string) $tag, '\\"'));
                }
            }
        }

        return [] === $parts ? null : \implode(' AND ', $parts);
    }

    /**
     * Creates both indexes and pushes their settings. Not part of the port:
     * this is provisioning, called by the console command and by CI in 6.3.
     *
     * Deliberately NOT fail-open: provisioning must fail loudly so a broken
     * index setup stops the job instead of leaving search silently degraded.
     * Re-running is safe — an already-existing index is tolerated, and settings
     * are idempotent.
     *
     * `index_already_exists` is NOT a synchronous HTTP error. Measured against
     * v1.54.3: a duplicate `POST /indexes` answers 202 and enqueues an
     * `indexCreation` task that later fails with that code — so the create call
     * must be waited on, or the tolerance would never fire and provisioning
     * would silently report success. Waiting also removes the race between
     * index creation and the settings PATCH that follows it.
     */
    public function ensureIndexes(): void
    {
        foreach ([$this->itemsIndex => IndexSettings::ITEMS, $this->collectionsIndex => IndexSettings::COLLECTIONS] as $uid => $settings) {
            $task = $this->client->createIndex($uid, ['primaryKey' => 'id']);
            $this->tolerateExistingIndex($this->client->waitForTask($task['taskUid'], self::PROVISION_TIMEOUT_MS));

            $this->client->index($uid)->updateSettings($settings);
        }
    }

    /**
     * Wipes both indexes without dropping them, so their settings and primary
     * key survive - re-provisioning after a delete would be a second source of
     * truth for `IndexSettings`.
     *
     * `waitForTask()` returns failed tasks instead of throwing, so the status is
     * checked explicitly: a silently failed wipe would leave ghost documents
     * while the rebuild adds fresh ones, which is exactly what 6.5 warned about.
     */
    public function resetIndexes(): void
    {
        foreach ([$this->itemsIndex, $this->collectionsIndex] as $uid) {
            $task = $this->client->index($uid)->deleteAllDocuments();
            $this->assertTaskSucceeded(
                $this->client->waitForTask($task['taskUid'], self::PROVISION_TIMEOUT_MS),
                \sprintf('wiping index "%s"', $uid),
            );
        }
    }

    /**
     * @return array{items: int, collections: int}
     */
    public function documentCounts(): array
    {
        return [
            'items' => (int) $this->client->index($this->itemsIndex)->stats()['numberOfDocuments'],
            'collections' => (int) $this->client->index($this->collectionsIndex)->stats()['numberOfDocuments'],
        ];
    }

    /**
     * @param array{status: string, error?: array{message?: string, code?: string}|null} $task
     */
    private function assertTaskSucceeded(array $task, string $operation): void
    {
        if ('failed' !== $task['status']) {
            return;
        }

        throw new \RuntimeException(\sprintf(
            'Meilisearch task failed while %s: %s (code: %s)',
            $operation,
            $task['error']['message'] ?? 'unknown error',
            $task['error']['code'] ?? 'none',
        ));
    }

    /**
     * @param array{status: string, error?: array{message?: string, code?: string}|null} $task
     */
    private function tolerateExistingIndex(array $task): void
    {
        if ('failed' !== $task['status']) {
            return;
        }

        $code = $task['error']['code'] ?? null;
        if ('index_already_exists' !== $code) {
            throw new \RuntimeException(\sprintf(
                'Index creation failed: %s (code: %s)',
                $task['error']['message'] ?? 'unknown error',
                $code ?? 'none',
            ));
        }
    }

    private function write(\Closure $operation): void
    {
        if ($this->circuitBreaker instanceof WriteCircuitBreaker && $this->circuitBreaker->isOpen()) {
            $this->circuitBreaker->logSkipped();

            return;
        }

        try {
            $operation();
        } catch (ExceptionInterface|ClientExceptionInterface $e) {
            $this->logger->warning('Search index write failed', ['exception' => $e]);
            $this->circuitBreaker?->recordFailure();
        }
    }
}
