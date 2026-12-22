<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Tag;

use App\Application\Common\Transaction\UnitOfWorkInterface;
use App\Application\Item\DTO\CreateItemDTO;
use App\Application\Item\Service\ItemService;
use App\Application\Item\Service\ItemSlotMapper;
use App\Application\Search\SearchIndexerInterface;
use App\Application\Tag\Service\TagService;
use App\Domain\Collection\Entity\Collection;
use App\Domain\Collection\ValueObject\CollectionName;
use App\Domain\Collection\ValueObject\Theme;
use App\Domain\Common\ValueObject\OwnerId;
use App\Domain\Item\Repository\ItemRepositoryInterface;
use App\Domain\Tag\Repository\TagRepositoryInterface;
use App\Domain\User\Entity\User;
use App\Domain\User\ValueObject\Email;
use App\Tests\Support\TestPasswordHasher;
use Dama\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagBulkRaceTest extends KernelTestCase
{
    private Connection $seed;
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = self::getContainer()->get('doctrine')->getManager();
        $this->connection = self::getContainer()->get('doctrine')->getConnection();
        $this->seed = DriverManager::getConnection($this->connection->getParams());
    }

    protected function tearDown(): void
    {
        $this->seed->close();
        parent::tearDown();
    }

    #[SkipDatabaseRollback]
    public function testItemCreateSeesCompetingCommittedTagInsideRepeatableReadTransaction(): void
    {
        $tagName = 'RaceTag_'.\bin2hex(\random_bytes(4));
        $seedId = \random_bytes(16);
        $tagInserted = false;

        $this->connection->beginTransaction();

        try {
            $user = User::register(
                name: 'Race User',
                email: Email::fromString('race_'.\bin2hex(\random_bytes(4)).'@example.com'),
                passwordHash: TestPasswordHasher::fixtureHash('Pass123!'),
            );
            $this->em->persist($user);
            $collection = Collection::create(
                OwnerId::fromBytes($user->getId()->toBytes()),
                CollectionName::fromString('Race Coll'),
                Theme::books(),
            );
            $this->em->persist($collection);
            $this->em->flush();

            // Establish a REPEATABLE READ read view on the tags table before
            // the competing commit; SELECT 1 would not open an InnoDB read view.
            $this->connection->fetchOne('SELECT COUNT(*) FROM tags');

            $this->seed->executeStatement(
                'INSERT INTO tags (id, name, created_at, updated_at) VALUES (?, ?, NOW(6), NOW(6))',
                [$seedId, $tagName],
                [ParameterType::BINARY, ParameterType::STRING],
            );
            $tagInserted = true;
            $this->assertFalse(
                $this->connection->fetchOne('SELECT id FROM tags WHERE name = ?', [$tagName]),
                'The competing tag must be invisible to the ordinary snapshot SELECT.',
            );

            $itemService = new ItemService(
                self::getContainer()->get(ItemRepositoryInterface::class),
                self::getContainer()->get(UnitOfWorkInterface::class),
                new TagService(self::getContainer()->get(TagRepositoryInterface::class)),
                new ItemSlotMapper(),
                $this->createStub(SearchIndexerInterface::class),
            );

            $item = $itemService->create(new CreateItemDTO('Race Item', tags: [$tagName]), $collection);

            $this->assertCount(1, $item->getTags());
            $this->assertSame($tagName, $item->getTags()[0]->getName()->value());
            $this->assertSame($seedId, $item->getTags()[0]->getId()->toBytes());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($tagInserted) {
                $this->seed->executeStatement('DELETE FROM tags WHERE name = ?', [$tagName]);
            }
        }
    }
}
