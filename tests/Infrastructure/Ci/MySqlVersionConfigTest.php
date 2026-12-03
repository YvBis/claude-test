<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Ci;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 10.23: MySQL moved to the 8.4 LTS line after 8.0 left support. The version
 * lives in five places that no runtime code reads, so nothing else in the
 * pipeline notices a stale pin: the local stack, the DBAL platform, two CI
 * service images and three CI DSNs.
 *
 * The split is inherent rather than accidental: GitHub Actions services cannot
 * read repository dotenv files, and Doctrine cannot read compose, so the guard
 * is the compensating control (same shape as NodeVersionConfigTest, 10.22).
 *
 * The untracked local `.env` is outside the guard by construction — it is not
 * in the repository, so CI has nothing to check; the value is edited by hand and
 * recorded in AssumptionLog.
 */
final class MySqlVersionConfigTest extends TestCase
{
    private const string IMAGE = 'mysql:8.4';

    private const string SERVER_VERSION = '8.4.0';

    private const string PROJECT_ROOT = __DIR__.'/../../..';

    public function testComposeRunsTheLtsImage(): void
    {
        $compose = $this->yaml('docker-compose.yml');

        self::assertSame(
            self::IMAGE,
            $compose['services']['db']['image'] ?? null,
            'The local stack (dev, tests, e2e) must run the supported MySQL line.',
        );
    }

    public function testDbalPinsThePlatform(): void
    {
        $doctrine = $this->yaml('config/packages/doctrine.yaml');

        self::assertSame(
            self::SERVER_VERSION,
            $doctrine['doctrine']['dbal']['server_version'] ?? null,
            'Three-part on purpose: DBAL selects MySQL84Platform only for version_compare(..., \'8.4.0\', \'>=\') and does not normalise the string.',
        );
    }

    public function testCiServicesRunTheLtsImage(): void
    {
        $images = [];
        foreach ($this->ciJobs() as $job) {
            foreach ($job['services'] ?? [] as $service) {
                if (\is_array($service) && \is_string($service['image'] ?? null) && \str_starts_with($service['image'], 'mysql:')) {
                    $images[] = $service['image'];
                }
            }
        }

        self::assertCount(2, $images, 'Two CI jobs start MySQL (static analysis and unit tests); a third would need its version pinned here too.');
        self::assertSame([self::IMAGE, self::IMAGE], $images);
    }

    public function testCiDsnNamesThePlatform(): void
    {
        $ci = (string) \file_get_contents(self::PROJECT_ROOT.'/.github/workflows/ci.yml');
        $declared = [];
        foreach ($this->ciJobs() as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                foreach (\is_array($step['env'] ?? null) ? $step['env'] : [] as $value) {
                    if (\is_string($value) && \str_contains($value, 'mysql://')) {
                        $declared[] = $value;
                    }
                }
            }
        }

        self::assertCount(3, $declared, 'Three CI steps declare a MySQL DSN by hand; a fourth must pin the platform too.');
        foreach ($declared as $dsn) {
            self::assertStringContainsString('?serverVersion='.self::SERVER_VERSION, $dsn, 'Every declared DSN must carry the three-part platform pin.');
        }

        \preg_match_all('/serverVersion=([^\s"&\'\\\\]+)/', $ci, $matches);
        self::assertSame(
            \array_fill(0, \count($declared), self::SERVER_VERSION),
            $matches[1],
            'Any serverVersion occurrence anywhere in ci.yml — declared or embedded — must be the three-part pin; "8.4" does not select MySQL84Platform.',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dotenvProvider(): iterable
    {
        yield '.env.test' => ['.env.test'];
        yield '.env.example' => ['.env.example'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dotenvProvider')]
    public function testTrackedDotenvFilesNameThePlatform(string $file): void
    {
        $contents = (string) \file_get_contents(self::PROJECT_ROOT.'/'.$file);

        self::assertStringContainsString('?serverVersion='.self::SERVER_VERSION, $contents, $file.' carries the test/example DSN; a stale pin there reaches the e2e stack through setup-ci.');
        \preg_match_all('/serverVersion=([^\s"&\'\\\\]+)/', $contents, $matches);
        self::assertSame([self::SERVER_VERSION], $matches[1], $file.' must name one three-part version; a bare 8.4 does not select MySQL84Platform.');
    }

    /**
     * @return array<string, mixed>
     */
    private function yaml(string $file): array
    {
        $parsed = Yaml::parseFile(self::PROJECT_ROOT.'/'.$file);

        if (!\is_array($parsed)) {
            self::fail($file.' does not parse into a map.');
        }

        return $parsed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ciJobs(): array
    {
        $workflow = $this->yaml('.github/workflows/ci.yml');
        $jobs = $workflow['jobs'] ?? [];

        if (!\is_array($jobs)) {
            self::fail('ci.yml does not parse into a jobs map.');
        }

        return \array_values(\array_filter($jobs, static fn (mixed $job): bool => \is_array($job)));
    }
}
