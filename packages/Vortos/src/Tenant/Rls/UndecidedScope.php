<?php

declare(strict_types=1);

namespace Vortos\Tenant\Rls;

/**
 * What a tenant policy does for a session whose scope nobody decided: no tenant bound, and not declared
 * system work either. Set once for the application in config/tenant.php; every tenant policy — the
 * framework's own (audit events, search documents) and the application's — is built from it.
 *
 * Every entry point decides a scope: a request from its token or its route, a console process (the
 * scheduler and the consumers) as system work. Undecided is then a missing decision, and the safe answer
 * to it is no rows. Allow exists for the way there: it keeps today's behaviour while the undecided uses
 * are found (VORTOS_TENANCY_AUDIT_UNSCOPED logs each one) and given a scope.
 */
enum UndecidedScope: string
{
    /** Undecided sessions read and write every tenant's rows. */
    case Allow = 'allow';

    /** Undecided sessions see no tenant's rows and write none. Only system scope crosses tenants. */
    case Refuse = 'refuse';

    /**
     * The policy expression for a table whose tenant is in $column: the bound tenant's rows to a tenant
     * session, every row to system scope, and to an undecided session everything (Allow) or nothing
     * (Refuse). A plain expression, so the planner keeps using the tenant column's index.
     */
    public function predicate(string $column): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a tenant column name.', $column));
        }

        $tenant = sprintf("current_setting('%s', true)", TenantSettings::TENANT);
        $scope  = sprintf("current_setting('%s', true)", TenantSettings::SCOPE);

        return match ($this) {
            self::Allow  => sprintf("(COALESCE(%s, '') = '' OR %s::text = %s)", $tenant, $column, $tenant),
            self::Refuse => sprintf(
                "(%s = '%s' OR (%s = '%s' AND %s::text = %s))",
                $scope,
                TenantSettings::SCOPE_SYSTEM,
                $scope,
                TenantSettings::SCOPE_TENANT,
                $column,
                $tenant,
            ),
        };
    }
}
