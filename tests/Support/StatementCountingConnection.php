<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class StatementCountingConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private StatementCounter $counter)
    {
        parent::__construct($connection);
    }

    #[\Override]
    public function query(string $sql): Result
    {
        $this->counter->record($sql);

        return parent::query($sql);
    }

    #[\Override]
    public function exec(string $sql): int|string
    {
        $this->counter->record($sql);

        return parent::exec($sql);
    }

    #[\Override]
    public function prepare(string $sql): Statement
    {
        return new StatementCountingStatement(parent::prepare($sql), $this->counter, $sql);
    }
}
