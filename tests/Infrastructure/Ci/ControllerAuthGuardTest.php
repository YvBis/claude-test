<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Ci;

use PHPUnit\Framework\TestCase;

/**
 * 10.12: the "no authenticated caller" preamble was duplicated in every
 * guarded action — eighteen copies of `getUser()` + `instanceof` + a bare
 * `unauthorized()`. They now go through `getUserOrThrow()`, and this scan
 * keeps them from growing back.
 *
 * The pattern is narrow on purpose: only the guard-form whose body returns a
 * bare `unauthorized()` is banned. The guest branch of the public collection
 * listing also narrows the caller, but answers 400 and must stay; guest
 * ternaries and the admin `assert()` are positive forms and unrelated.
 *
 * Known blind spot: a future inline 401 written in another shape (for example
 * `if (null === $user) { return $this->unauthorized(); }`) passes the scan.
 * The guard is a tripwire for the idiom it replaced, not a proof that every
 * identity check throws.
 */
final class ControllerAuthGuardTest extends TestCase
{
    private const string CONTROLLERS = __DIR__.'/../../../src/Infrastructure/Api/Controller';

    public function testGuardedActionsUseTheIdentityHelper(): void
    {
        $offenders = [];
        foreach (self::phpFiles(self::CONTROLLERS) as $file) {
            $source = (string) \file_get_contents($file);
            if (\preg_match_all('/if \(!\$\w+ instanceof User\) \{\s*return \$this->unauthorized\(\);/', $source, $matches)) {
                $offenders[] = $file.' ('.\count($matches[0]).')';
            }
        }

        self::assertSame([], $offenders, 'Authenticated actions must use getUserOrThrow(); a returned 401 belongs to the subscriber envelope only.');
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && 'php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
