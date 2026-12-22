<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class StatementCountingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private StatementCounter $counter, private string $sql)
    {
        parent::__construct($statement);
    }

    #[\Override]
    public function execute(): Result
    {
        $this->counter->record($this->sql);

        return parent::execute();
    }
}
