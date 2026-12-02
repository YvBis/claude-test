<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Ci;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 10.22: Node exists in this repository only inside the `e2e` job, where it
 * runs a third-party binary (Bruno CLI) on the runner. That makes the version a
 * security surface with no other guard: `composer audit` covers Packagist only,
 * and nothing else in the pipeline reads a Node version. The line was found on
 * an end-of-life branch by an external scan, not by our gates.
 *
 * The guard reads the workflow file because the fact lives outside PHP: no
 * in-kernel test can observe which Node the runner installs. It parses YAML
 * rather than matching text so that a legitimate reformat (quote style, key
 * order, an extra `cache:` key) does not turn into a false red.
 */
final class NodeVersionConfigTest extends TestCase
{
    private const string CI = __DIR__.'/../../../.github/workflows/ci.yml';

    private const string SETUP_NODE_ACTION_PREFIX = 'actions/setup-node@';

    private const string PINNED = '24';

    public function testCiPinsAnLtsNodeLine(): void
    {
        $versions = $this->setupNodePins();

        self::assertCount(1, $versions, 'ci.yml must pin Node in exactly one place; a second, divergent pin silently wins depending on step order.');
        self::assertSame(self::PINNED, $versions[0], 'The e2e job runs Bruno CLI on this Node; see PRD/10.22 for why this line replaced an end-of-life branch.');
    }

    public function testThePinBelongsToSetupNode(): void
    {
        self::assertContains(
            self::PINNED,
            $this->setupNodePins(),
            'node-version must sit in the `with:` block of an actions/setup-node step; a version written anywhere else pins nothing.',
        );
    }

    /**
     * @return list<string>
     */
    private function setupNodePins(): array
    {
        $pins = [];
        foreach ($this->steps() as $step) {
            $uses = $step['uses'] ?? null;
            if (!\is_string($uses) || !\str_starts_with($uses, self::SETUP_NODE_ACTION_PREFIX)) {
                continue;
            }

            $with = $step['with'] ?? [];
            $version = \is_array($with) ? ($with['node-version'] ?? null) : null;
            if (\is_scalar($version)) {
                $pins[] = (string) $version;
            }
        }

        return $pins;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function steps(): array
    {
        $workflow = Yaml::parseFile(self::CI);

        if (!\is_array($workflow) || !\is_array($workflow['jobs'] ?? null)) {
            self::fail('ci.yml does not parse into a jobs map.');
        }

        $steps = [];
        foreach ($workflow['jobs'] as $job) {
            $jobSteps = \is_array($job) ? ($job['steps'] ?? []) : [];
            foreach (\is_array($jobSteps) ? $jobSteps : [] as $step) {
                if (\is_array($step)) {
                    $steps[] = $step;
                }
            }
        }

        return $steps;
    }
}
