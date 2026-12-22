<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Tag;

use App\Application\Tag\Service\TagService;
use App\Tests\Support\StatementCounter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagResolutionStatementCountTest extends KernelTestCase
{
    private TagService $tagService;
    private StatementCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tagService = self::getContainer()->get(TagService::class);
        $this->counter = self::getContainer()->get(StatementCounter::class);
        self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT 1');
        $this->counter->reset();
    }

    protected function tearDown(): void
    {
        $this->counter->stop();
        parent::tearDown();
    }

    public function testTwentyExistingTagsTakeTwoStatements(): void
    {
        $names = $this->names();
        $this->tagService->resolveByNames($names);
        $this->counter->reset();

        $this->tagService->resolveByNames($names);

        $this->assertSame(2, $this->counter->count(), \implode("\n", $this->counter->all()));
    }

    public function testTwentyNewTagsTakeFourStatements(): void
    {
        $names = [];

        for ($i = 1; $i <= 20; ++$i) {
            $names[] = 'CountNew'.$i.'_'.\substr((string) \hrtime(true), -6);
        }

        $this->tagService->resolveByNames($names);

        $this->assertSame(4, $this->counter->count(), \implode("\n", $this->counter->all()));
    }

    public function testEmptyInputTakesNoStatements(): void
    {
        $this->assertSame([], $this->tagService->resolveByNames([]));
        $this->assertSame(0, $this->counter->count());
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        $names = [];

        for ($i = 1; $i <= 20; ++$i) {
            $names[] = 'CountExisting'.$i.'_'.\substr((string) \hrtime(true), -6);
        }

        return $names;
    }
}
