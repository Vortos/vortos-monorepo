<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\Scope;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** @internal {@see TenantScopeMiddleware} */
final class TenantScopeStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly TenantScopeConnection $connection)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        // At execute, not prepare: the scope that matters is the one in force when it runs.
        $this->connection->sync();

        return parent::execute();
    }
}
