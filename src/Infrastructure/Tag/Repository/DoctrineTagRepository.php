<?php

declare(strict_types=1);

namespace App\Infrastructure\Tag\Repository;

use App\Domain\Tag\Entity\Tag;
use App\Domain\Tag\Repository\TagRepositoryInterface;
use App\Domain\Tag\ValueObject\TagId;
use App\Domain\Tag\ValueObject\TagName;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Tag>
 */
final class DoctrineTagRepository extends ServiceEntityRepository implements TagRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tag::class);
    }

    #[\Override]
    public function save(Tag $tag): void
    {
        $this->getEntityManager()->persist($tag);
    }

    #[\Override]
    public function remove(Tag $tag): void
    {
        $this->getEntityManager()->remove($tag);
    }

    #[\Override]
    public function findById(TagId $id): ?Tag
    {
        return $this->find($id->toBytes());
    }

    #[\Override]
    public function findByName(TagName $name): ?Tag
    {
        return $this->createQueryBuilder('t')
            ->where('t.name.value = :name')
            ->setParameter('name', $name->value())
            ->getQuery()
            ->getOneOrNullResult();
    }

    #[\Override]
    public function getOrCreateMany(array $tagNames): array
    {
        if ([] === $tagNames) {
            return [];
        }

        $entries = [];
        foreach ($tagNames as $ordinal => $tagName) {
            $entries[] = ['ordinal' => $ordinal, 'name' => $tagName];
        }

        $canonicalIds = $this->mapByName($entries);
        $missing = [];
        foreach ($entries as $entry) {
            if (!isset($canonicalIds[$entry['ordinal']])) {
                $missing[] = $entry;
            }
        }

        if ([] !== $missing) {
            $this->insertMissing($missing);
            $canonicalIds += $this->mapByName($missing, lock: true);
        }

        $orderedIds = [];
        $orderedNames = [];
        $seen = [];
        foreach ($entries as $entry) {
            $id = $canonicalIds[$entry['ordinal']] ?? throw new \RuntimeException(
                \sprintf('Tag "%s" not found after upsert', $entry['name']->value()),
            );
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $orderedIds[] = $id;
                $orderedNames[$id] = $entry['name']->value();
            }
        }

        $tags = $this->hydrateByIds($orderedIds, [] !== $missing);
        $byId = [];
        foreach ($tags as $tag) {
            $byId[$tag->getId()->toBytes()] = $tag;
        }

        $result = [];
        foreach ($orderedIds as $id) {
            $result[] = $byId[$id] ?? throw new \RuntimeException(
                \sprintf('Tag "%s" disappeared after upsert', $orderedNames[$id]),
            );
        }

        return $result;
    }

    /**
     * @param list<array{ordinal: int, name: TagName}> $entries
     *
     * @return array<int, string> ordinal => canonical binary id
     */
    private function mapByName(array $entries, bool $lock = false): array
    {
        $selects = [];
        $params = [];
        foreach ($entries as $entry) {
            $selects[] = 'SELECT CAST(? AS UNSIGNED) AS ordinal, CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci AS name';
            $params[] = $entry['ordinal'];
            $params[] = $entry['name']->value();
        }

        $sql = 'SELECT v.ordinal, t.id FROM ('.\implode(' UNION ALL ', $selects).') v '
            .'JOIN tags t ON t.name = v.name ORDER BY v.ordinal';
        if ($lock) {
            $sql .= ' FOR SHARE';
        }

        $rows = $this->getEntityManager()->getConnection()->executeQuery($sql, $params)->fetchAllAssociative();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['ordinal']] = (string) $row['id'];
        }

        return $map;
    }

    /**
     * @param list<array{ordinal: int, name: TagName}> $missing
     */
    private function insertMissing(array $missing): void
    {
        $placeholders = [];
        $params = [];
        $types = [];
        foreach ($missing as $entry) {
            $tag = Tag::create($entry['name']);
            $placeholders[] = '(?, ?, ?, ?)';
            $params[] = $tag->getId()->toBytes();
            $params[] = $tag->getName()->value();
            $params[] = $tag->getCreatedAt()->format('Y-m-d H:i:s.u');
            $params[] = $tag->getUpdatedAt()->format('Y-m-d H:i:s.u');
            $types[] = ParameterType::BINARY;
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::STRING;
        }

        $sql = 'INSERT INTO tags (id, name, created_at, updated_at) VALUES '
            .\implode(', ', $placeholders)
            .' ON DUPLICATE KEY UPDATE id = id';
        $this->getEntityManager()->getConnection()->executeStatement($sql, $params, $types);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<Tag>
     */
    private function hydrateByIds(array $ids, bool $lock): array
    {
        $query = $this->createQueryBuilder('t')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::BINARY)
            ->getQuery();

        if ($lock && $this->getEntityManager()->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_READ);
        }

        return $query->getResult();
    }

    #[\Override]
    public function search(?string $term, int $limit = 50, int $offset = 0): array
    {
        $qb = $this->createQueryBuilder('t')
            ->orderBy('t.name.value', \SortDirection::Ascending)
            // fwd-27: unreachable in practice (names are unique), but pins a
            // total order like every other listing.
            ->addOrderBy('t.id', \SortDirection::Ascending);

        if (null !== $term) {
            $qb->andWhere('t.name.value LIKE :term')
                ->setParameter('term', '%'.\addcslashes($term, '%_\\').'%');
        }

        return $qb
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
    }
}
