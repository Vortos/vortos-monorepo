<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\UnscopedAccess;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** Hands every statement to {@see UnscopedTenantAccessRecorder}; changes nothing. */
final class UnscopedTenantAccessMiddleware implements Middleware
{
    public function __construct(private readonly UnscopedTenantAccessRecorder $recorder) {}

    public function wrap(Driver $driver): Driver
    {
        if (!$this->recorder->enabled()) {
            return $driver;
        }

        $recorder = $this->recorder;

        return new class ($driver, $recorder) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly UnscopedTenantAccessRecorder $recorder)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                $raw = parent::connect($params);

                return new class ($raw, $this->recorder) extends AbstractConnectionMiddleware {
                    public function __construct(private readonly DriverConnection $raw, private readonly UnscopedTenantAccessRecorder $recorder)
                    {
                        parent::__construct($raw);
                    }

                    public function query(string $sql): Result
                    {
                        $this->recorder->observe($this->raw, $sql);

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        $this->recorder->observe($this->raw, $sql);

                        return parent::exec($sql);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $raw = $this->raw;
                        $recorder = $this->recorder;

                        return new class (parent::prepare($sql), $recorder, $raw, $sql) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly UnscopedTenantAccessRecorder $recorder, private readonly DriverConnection $raw, private readonly string $sql)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                // At execute, not prepare: the scope that matters is the one in force when it runs.
                                $this->recorder->observe($this->raw, $this->sql);

                                return parent::execute();
                            }
                        };
                    }
                };
            }
        };
    }
}
