<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\UnscopedAccess;

/**
 * Told once per (entry point, table, statement verb) per process when a tenant table is used with no
 * tenant scope decided. Tag an implementation {@see self::TAG}; the metrics package counts them.
 *
 * Must not throw and must not touch the database: it runs inside the statement being recorded.
 */
interface UnscopedTenantAccessListener
{
    public const TAG = 'vortos.tenancy.unscoped_access_listener';

    public function unscopedTenantAccess(string $entry, string $table, string $verb): void;
}
