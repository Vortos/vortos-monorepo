<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\Scope;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Vortos\Tenant\Rls\TenantSettings;
use Vortos\Tenant\TenantContext;

/**
 * Keeps every database session's tenant settings equal to the {@see TenantContext}, so row-level
 * security judges each statement by the scope the application is in when it runs.
 *
 * Two session settings, read by the tenant policies:
 *   - app.current_tenant — the tenant's id, or '' when there is none;
 *   - app.tenant_scope   — 'tenant', 'system' (deliberately every tenant), or '' (nothing decided).
 *
 * The context is the one source of truth; the settings follow it, lazily: before each statement, the
 * connection compares the scope it last told the server with the context's, and only when they differ
 * sends one set_config first. That covers what binding at fixed points could not: a scope changed
 * mid-request (runAs, runAsSystem) with no transaction around it, every connection of the process
 * (the ORM's as well, through the middleware bridge), a reconnect (a new session starts unbound), and
 * a rollback, which takes back a set_config made inside the transaction (so the connection forgets what
 * it told the server and says it again).
 *
 * Session-level settings, so a direct connection is required: behind a transaction-pooling proxy a
 * session setting would leak to another client.
 */
final class TenantScopeMiddleware implements Middleware
{
    public const TENANT_SETTING = TenantSettings::TENANT;
    public const SCOPE_SETTING  = TenantSettings::SCOPE;

    public function __construct(private readonly ?TenantContext $tenantContext) {}

    public function wrap(Driver $driver): Driver
    {
        return $this->tenantContext === null ? $driver : new TenantScopeDriver($driver, $this->tenantContext);
    }
}
