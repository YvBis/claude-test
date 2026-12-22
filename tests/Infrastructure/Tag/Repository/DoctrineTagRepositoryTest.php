<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Tag\Repository;

use App\Domain\Tag\Entity\Tag;
use App\Domain\Tag\Repository\TagRepositoryInterface;
use App\Domain\Tag\ValueObject\TagName;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineTagRepositoryTest extends KernelTestCase
{
    private TagRepositoryInterface $repo;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = self::getContainer()->get(TagRepositoryInterface::class);
        $this->em = self::getContainer()->get('doctrine')->getManager();
    }

    private function countByName(string $name): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM tags WHERE name = ?',
            [$name],
        );
    }

    public function testSaveAndFindById(): void
    {
        $tag = Tag::create(TagName::fromString('Books'));
        $this->repo->save($tag);
        $this->em->flush();

        $found = $this->repo->findById($tag->getId());

        $this->assertNotNull($found);
        $this->assertSame('Books', $found->getName()->value());
        $this->assertTrue($found->getId()->equals($tag->getId()));
    }

    public function testFindByNameIsCaseInsensitive(): void
    {
        $tag = Tag::create(TagName::fromString('Books'));
        $this->repo->save($tag);
        $this->em->flush();

        $found = $this->repo->findByName(TagName::fromString('books'));

        $this->assertNotNull($found);
        $this->assertSame('Books', $found->getName()->value());
        $this->assertTrue($found->getId()->equals($tag->getId()));
    }

    public function testFindByNameReturnsNullWhenNotFound(): void
    {
        $found = $this->repo->findByName(TagName::fromString('Nonexistent'));

        $this->assertNull($found);
    }

    public function testSearchReturnsNameAscendingOrder(): void
    {
        // fwd-27: Tag names are unique, so the id tie-breaker is unreachable by
        // construction — this pins the primary order only. Repo has no clock.
        foreach (['Zulu', 'Alpha', 'Mike'] as $name) {
            $this->em->persist(Tag::create(TagName::fromString($name)));
        }
        $this->em->flush();

        $found = $this->repo->search(null);

        $this->assertSame(
            ['Alpha', 'Mike', 'Zulu'],
            \array_map(static fn (Tag $tag): string => $tag->getName()->value(), $found),
        );
    }

    public function testRemoveDeletesTag(): void
    {
        $tag = Tag::create(TagName::fromString('ToRemove'));
        $this->repo->save($tag);
        $this->em->flush();

        $this->repo->remove($tag);
        $this->em->flush();

        $this->assertNull($this->repo->findById($tag->getId()));
    }

    public function testGetOrCreateManyCreatesNewTagsInInputOrder(): void
    {
        $tags = $this->repo->getOrCreateMany([
            TagName::fromString('NewTag'),
            TagName::fromString('OtherTag'),
        ]);

        $this->assertSame(['NewTag', 'OtherTag'], \array_map(static fn (Tag $tag): string => $tag->getName()->value(), $tags));
        $this->assertSame(1, $this->countByName('NewTag'));
        $this->assertSame(1, $this->countByName('OtherTag'));
        $found = $this->repo->findByName(TagName::fromString('newtag'));
        $this->assertNotNull($found);
        $this->assertTrue($tags[0]->getId()->equals($found->getId()));
    }

    public function testGetOrCreateManyReturnsExistingTagsCaseInsensitive(): void
    {
        $existing = Tag::create(TagName::fromString('Books'));
        $this->repo->save($existing);
        $this->em->flush();

        $resolved = $this->repo->getOrCreateMany([TagName::fromString('books')]);

        $this->assertCount(1, $resolved);
        $this->assertTrue($resolved[0]->getId()->equals($existing->getId()));
        $this->assertSame('Books', $resolved[0]->getName()->value());
        $this->assertSame(1, $this->countByName('Books'));
    }

    public function testGetOrCreateManyDeduplicatesCaseAndAccentVariantsInOneCall(): void
    {
        $resolved = $this->repo->getOrCreateMany([
            TagName::fromString('Café'),
            TagName::fromString('cafe'),
            TagName::fromString('Café'),
        ]);

        $this->assertCount(1, $resolved);
        $this->assertSame('Café', $resolved[0]->getName()->value());
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM tags WHERE name = 'cafe'"));
    }

    public function testGetOrCreateManyReturnsEmptyForEmptyInput(): void
    {
        $this->assertSame([], $this->repo->getOrCreateMany([]));
    }

    public function testGetOrCreateManyMergesExistingAndNewInFirstOccurrenceOrder(): void
    {
        $existing = Tag::create(TagName::fromString('Books'));
        $this->repo->save($existing);
        $this->em->flush();

        $resolved = $this->repo->getOrCreateMany([
            TagName::fromString('NewAfter'),
            TagName::fromString('books'),
            TagName::fromString('NewAfter'),
            TagName::fromString('FinalNew'),
        ]);

        $this->assertSame(
            ['NewAfter', 'Books', 'FinalNew'],
            \array_map(static fn (Tag $tag): string => $tag->getName()->value(), $resolved),
        );
        $this->assertTrue($resolved[1]->getId()->equals($existing->getId()));
        $this->assertSame(1, $this->countByName('NewAfter'));
        $this->assertSame(1, $this->countByName('FinalNew'));
    }

    public function testGetOrCreateManyTwiceReturnsSameTagsWithoutDuplicates(): void
    {
        $first = $this->repo->getOrCreateMany([TagName::fromString('RaceTag')]);
        $second = $this->repo->getOrCreateMany([TagName::fromString('RaceTag')]);

        $this->assertTrue($first[0]->getId()->equals($second[0]->getId()));
        $this->assertSame(1, $this->countByName('RaceTag'));
    }
}
