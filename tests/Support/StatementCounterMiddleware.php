<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;

final readonly class StatementCounterMiddleware implements MiddlewareInterface
{
    public function __construct(private StatementCounter $counter)
    {
    }

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->counter) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private StatementCounter $counter)
            {
                parent::__construct($driver);
            }

            #[\Override]
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new StatementCountingConnection(parent::connect($params), $this->counter);
            }
        };
    }
}
