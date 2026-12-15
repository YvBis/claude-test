<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Ci;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * fwd-37: Dependabot replaces the three hand-made lock-only fix-it PRs
 * (10.17/10.20/10.21). The shape is the contract: security updates only,
 * lockfile only, one grouped PR per wave, composer only.
 *
 * Each key is load-bearing. `open-pull-requests-limit: 0` is what stops
 * version-update noise (security PRs have their own fixed limit);
 * `lockfile-only` is what keeps `composer.json` untouched (project policy);
 * `applies-to: security-updates` is what makes the group fire on security
 * waves instead of defaulting to version updates. A docker ecosystem would
 * break the ADR/0001 MINOR-tag pin on the Meilisearch image, so composer
 * must be the only entry.
 */
final class DependabotConfigTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../.github/dependabot.yml';

    public function testConfiguresExactlyOneComposerEntry(): void
    {
        $updates = $this->updates();

        self::assertCount(1, $updates);
        self::assertSame('composer', $updates[0]['package-ecosystem'] ?? null);
        self::assertSame('/', $updates[0]['directory'] ?? null);
    }

    public function testVersionUpdatesAreDisabledAndSecurityOnesGrouped(): void
    {
        $entry = $this->updates()[0] ?? [];

        self::assertSame(0, $entry['open-pull-requests-limit'] ?? null, 'Without 0, weekly version PRs bury the security waves this config exists for.');
        self::assertSame('weekly', $entry['schedule']['interval'] ?? null);

        $groups = $entry['groups'] ?? [];
        self::assertIsArray($groups);
        self::assertCount(1, $groups, 'One group per wave, like the three manual lock-only PRs it replaces.');
        self::assertArrayHasKey('security-fixes', $groups, 'The group identifier is part of branch/PR titles; a rename to an invalid identifier breaks Dependabot while a key-count assert stays green.');

        $group = \array_values($groups)[0] ?? [];
        self::assertSame('security-updates', $group['applies-to'] ?? null, 'Without applies-to the group defaults to version updates and never fires on a security wave.');
        self::assertSame(['*'], $group['patterns'] ?? null);
    }

    public function testBumpsStayLockOnly(): void
    {
        $entry = $this->updates()[0] ?? [];

        self::assertSame('lockfile-only', $entry['versioning-strategy'] ?? null, 'The project rule is lock-only bumps; the strategy makes it mechanical instead of disciplinary.');
        self::assertSame('chore', $entry['commit-message']['prefix'] ?? null, 'Bot commits follow the repo Conventional Commits convention, not Dependabot defaults.');
    }

    /**
     * @return array<int|string, mixed>
     */
    private function updates(): array
    {
        $config = Yaml::parseFile(self::FILE);

        if (!\is_array($config) || 2 !== ($config['version'] ?? null) || !\is_array($config['updates'] ?? null)) {
            self::fail('dependabot.yml does not parse into a version-2 updates map.');
        }

        return $config['updates'];
    }
}
