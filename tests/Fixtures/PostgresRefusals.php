<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Tests\Fixtures;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * Refuses what PostgreSQL does, an integer beyond the 32 bits of a column and a text that is
 * not UTF-8: SQLite takes both and finds nothing, which would hide the error a site gets.
 */
final class PostgresRefusals implements Middleware
{
    public const int MAX = 2_147_483_647;

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare($sql)) extends AbstractStatementMiddleware {
                            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
                            {
                                if (\is_int($value) && abs($value) > PostgresRefusals::MAX) {
                                    throw new \RangeException(sprintf('SQLSTATE[22003]: value "%d" is out of range for type integer', $value));
                                }

                                if (\is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                                    throw new \RangeException('SQLSTATE[22021]: invalid byte sequence for encoding "UTF8"');
                                }

                                parent::bindValue($param, $value, $type);
                            }
                        };
                    }
                };
            }
        };
    }
}
