<?php

declare(strict_types=1);

namespace Vortos\Tenant\Rls;

/**
 * The database session settings that carry the TenantContext to row-level security. The persistence
 * layer keeps them equal to the context before every statement; tenant policies read them.
 */
final class TenantSettings
{
    /** The bound tenant's id, or '' when there is none. */
    public const TENANT = 'app.current_tenant';

    /** 'tenant', 'system' (deliberately every tenant), or '' (nothing decided). */
    public const SCOPE = 'app.tenant_scope';

    public const SCOPE_TENANT = 'tenant';
    public const SCOPE_SYSTEM = 'system';

    private function __construct() {}
}
