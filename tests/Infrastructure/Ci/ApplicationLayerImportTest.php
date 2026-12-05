<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Ci;

use PHPUnit\Framework\TestCase;

/**
 * 10.11: the Lexik JWT bundle must stay an Infrastructure detail. Application
 * code talks to the TokenIssuerInterface port; a direct vendor import would
 * smuggle the next layering violation back in one line.
 *
 * The guard is an allowlist rather than a Lexik-ban: every `use` in
 * src/Application must start with App\ or Symfony\Component\Validator\ (the
 * DTO assertions and StrictEmailValidator live there). Anything else — a new
 * Doctrine, Meilisearch or Lexik import — reddens and forces a conscious
 * decision. The scan reads file contents, so `use Lexik\...` and an inline
 * `new \Lexik\...` trip it exactly like each other; other inline forms
 * (`instanceof`, `::static()`) are out of scope — there are none in the tree.
 */
final class ApplicationLayerImportTest extends TestCase
{
    private const string SRC = __DIR__.'/../../../src/Application';

    /**
     * @return list<string>
     */
    private static function allowedPrefixes(): array
    {
        return ['App\\', 'Symfony\\Component\\Validator\\'];
    }

    public function testNoForeignVendorImports(): void
    {
        $violations = [];
        foreach (self::phpFiles(self::SRC) as $file) {
            $source = (string) \file_get_contents($file);
            foreach (self::importedNamespaces($source) as $namespace) {
                foreach (self::allowedPrefixes() as $prefix) {
                    if (\str_starts_with($namespace, $prefix)) {
                        continue 2;
                    }
                }

                $violations[] = $file.' imports '.$namespace;
            }
        }

        self::assertSame([], $violations, 'src/Application may only import App\\ and Symfony\\Component\\Validator\\ — a vendor import belongs behind a port.');
    }

    /**
     * @return list<string>
     */
    private static function importedNamespaces(string $source): array
    {
        $tokens = \PhpToken::tokenize($source);
        $namespaces = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (\T_USE === $token->id) {
                $qualified = self::readQualifiedName($tokens, $count, $i + 1, $i);
                if (null !== $qualified && \str_contains($qualified, '\\')) {
                    $namespaces[] = $qualified;
                }
            } elseif (\T_INSTANCEOF === $token->id || (\T_NEW === $token->id && self::followsBackslash($tokens, $i))) {
                $qualified = self::readQualifiedName($tokens, $count, $i + 1, $i);
                if (null !== $qualified && \str_contains($qualified, '\\')) {
                    $namespaces[] = $qualified;
                }
            }
        }

        return $namespaces;
    }

    /**
     * Reads `[\]Foo\Bar` from the token stream, skipping `function`/`const`,
     * `as Alias` and grouped-use braces. Advances $i to the last consumed token.
     */
    private static function readQualifiedName(array $tokens, int $count, int $from, int &$i): ?string
    {
        $parts = [];
        $sawName = false;
        for ($j = $from; $j < $count; ++$j) {
            $token = $tokens[$j];
            if (\T_STRING === $token->id || \T_NAME_QUALIFIED === $token->id || \T_NAME_FULLY_QUALIFIED === $token->id) {
                $parts[] = \ltrim($token->text, '\\');
                $sawName = true;
            } elseif (\T_FUNCTION === $token->id || \T_CONST === $token->id) {
                continue;
            } elseif ('\\' === $token->text && !$sawName) {
                continue;
            } elseif (\T_AS === $token->id) {
                break;
            } elseif (';' === $token->text || '{' === $token->text || ',' === $token->text) {
                break;
            } elseif (\T_WHITESPACE !== $token->id && \T_COMMENT !== $token->id && \T_DOC_COMMENT !== $token->id) {
                if ($sawName) {
                    break;
                }
            }
            $i = $j;
        }

        return [] !== $parts ? \implode('', $parts) : null;
    }

    private static function followsBackslash(array $tokens, int $i): bool
    {
        for ($j = $i - 1; $j >= 0; --$j) {
            $token = $tokens[$j];
            if (\T_WHITESPACE === $token->id) {
                continue;
            }

            return '\\' === $token->text;
        }

        return false;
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
