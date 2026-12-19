<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\Scope;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Vortos\Tenant\Rls\TenantSettings;
use Vortos\Tenant\TenantContext;

/** @internal {@see TenantScopeMiddleware} */
final class TenantScopeConnection extends AbstractConnectionMiddleware
{
    /** The scope this session was last told, as "scope:tenant"; null when the server's value is not known. */
    private ?string $told = null;

    public function __construct(DriverConnection $connection, private readonly TenantContext $tenantContext)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TenantScopeStatement(parent::prepare($sql), $this);
    }

    public function query(string $sql): Result
    {
        $this->sync();

        try {
            return parent::query($sql);
        } finally {
            $this->forgetOnRollback($sql);
        }
    }

    public function exec(string $sql): int|string
    {
        $this->sync();

        try {
            return parent::exec($sql);
        } finally {
            $this->forgetOnRollback($sql);
        }
    }

    public function beginTransaction(): void
    {
        // Told before the transaction opens, so the setting is the session's own and outlives a rollback.
        $this->sync();
        parent::beginTransaction();
    }

    public function rollBack(): void
    {
        try {
            parent::rollBack();
        } finally {
            $this->told = null;
        }
    }

    /** Tell the server the context's scope, if it is not what the server was last told. */
    public function sync(): void
    {
        $decision = $this->tenantContext->scopingDecision();
        [$tenant, $scope] = match (true) {
            $decision === null                  => ['', ''],
            $decision === TenantContext::SYSTEM => ['', TenantSettings::SCOPE_SYSTEM],
            default                             => [$decision, TenantSettings::SCOPE_TENANT],
        };

        $key = $scope . ':' . $tenant;
        if ($key === $this->told) {
            return;
        }

        parent::exec(sprintf(
            "SELECT set_config('%s', %s, false), set_config('%s', %s, false)",
            TenantScopeMiddleware::TENANT_SETTING,
            parent::quote($tenant),
            TenantScopeMiddleware::SCOPE_SETTING,
            parent::quote($scope),
        ));
        $this->told = $key;
    }

    /** ROLLBACK and ROLLBACK TO SAVEPOINT arrive as SQL too, and take back a setting made after they began. */
    private function forgetOnRollback(string $sql): void
    {
        if (preg_match('/^\s*ROLLBACK\b/i', $sql) === 1) {
            $this->told = null;
        }
    }
}
