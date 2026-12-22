<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class StatementCounter
{
    /** @var list<string> */
    private array $statements = [];

    private bool $enabled = false;

    public function reset(): void
    {
        $this->statements = [];
        $this->enabled = true;
    }

    public function stop(): void
    {
        $this->enabled = false;
    }

    public function record(string $sql): void
    {
        if ($this->enabled) {
            $this->statements[] = $sql;
        }
    }

    public function count(): int
    {
        return \count($this->all());
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return \array_values(\array_filter(
            $this->statements,
            static function (string $sql): bool {
                $normalized = \strtoupper(\ltrim($sql));

                foreach (['BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE SAVEPOINT', 'SET TRANSACTION'] as $control) {
                    if ($normalized === $control || \str_starts_with($normalized, $control.' ')) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }
}
