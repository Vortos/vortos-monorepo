<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\UnscopedAccess;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Psr\Log\LoggerInterface;
use Throwable;
use Vortos\Tenant\TenantContext;

/**
 * Finds every place that reads or writes a tenant table with NO tenant scope decided: neither a tenant
 * (TenantContext::set / runAs) nor an explicit system scope (runAsSystem).
 *
 * Row-level security lets such a session see every tenant's rows today, because public pages, consumers,
 * the scheduler and console commands run unbound and read across tenants by design. Making the policies
 * refuse an unbound session (fail closed) first needs the list of those places, each then given an explicit
 * scope. That list cannot be read from the code: raw SQL is everywhere. This records it from the running
 * system: one warning per (entry point, table) per process, naming the HTTP route or console command.
 *
 * Off unless VORTOS_TENANCY_AUDIT_UNSCOPED is on. It never changes a query, and it never logs SQL text,
 * values or ids: only the table name, the statement verb and the entry point.
 *
 * Each finding is also handed to the tagged {@see UnscopedTenantAccessListener}s (the metrics package
 * counts them, so an alert can fire), and kept in {@see recorded()} when it was reached through an entry
 * point, so a test suite that drives real requests can fail on it before the code ships.
 */
final class UnscopedTenantAccessRecorder
{
    private string $entry = 'unknown';

    /** @var array<string, true> */
    private array $seen = [];

    private ?string $pattern = null;

    private bool $loading = false;

    /** @var list<array{entry: string, table: string, verb: string}> */
    private array $recorded = [];

    /** @param list<string> $tenantColumns columns that make a table a tenant table */
    public function __construct(
        private readonly ?TenantContext $tenantContext,
        private readonly LoggerInterface $logger,
        private readonly array $tenantColumns = ['organization_id', 'organisation_id', 'tenant_id', 'org_id'],
        private readonly bool $enabled = false,
        /** @var iterable<UnscopedTenantAccessListener> */
        private readonly iterable $listeners = [],
    ) {}

    public function enabled(): bool
    {
        return $this->enabled && $this->tenantContext !== null;
    }

    /** The HTTP route or console command now running; set by the entry-point listeners. */
    public function enter(string $entry): void
    {
        $this->entry = $entry === '' ? 'unknown' : $entry;
    }

    public function entry(): string
    {
        return $this->entry;
    }

    public function observe(DriverConnection $raw, string $sql): void
    {
        if (!$this->enabled || $this->loading || $this->tenantContext === null || $this->tenantContext->scopingDecision() !== null) {
            return;
        }

        $pattern = $this->pattern($raw);
        if ($pattern === '' || preg_match_all($pattern, $sql, $matches) === 0) {
            return;
        }

        $verb = strtolower((string) strtok(ltrim($sql), " \n\t("));

        foreach (array_unique(array_map('strtolower', $matches[1])) as $table) {
            $key = $this->entry . '|' . $table . '|' . $verb;
            if (isset($this->seen[$key])) {
                continue;
            }
            $this->seen[$key] = true;

            $this->logger->warning('Tenant table used with no tenant scope', [
                'tenancy_audit' => 'unscoped',
                'entry'         => $this->entry,
                'table'         => $table,
                'verb'          => $verb,
            ]);

            // Outside an entry point (application boot, a test's own fixtures) no caller is being served.
            if ($this->entry !== 'unknown') {
                $this->recorded[] = ['entry' => $this->entry, 'table' => $table, 'verb' => $verb];
            }

            foreach ($this->listeners as $listener) {
                try {
                    $listener->unscopedTenantAccess($this->entry, $table, $verb);
                } catch (Throwable) {
                    // Recording must never fail the statement it observes.
                }
            }
        }
    }

    /**
     * What this process recorded through an entry point (an HTTP route or a console command), oldest first.
     *
     * @return list<array{entry: string, table: string, verb: string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /** Forgets what was recorded, so the next use is recorded (and told) again; for test suites. */
    public function reset(): void
    {
        $this->recorded = [];
        $this->seen = [];
    }

    /** One alternation of every tenant table, read once per process straight from the driver connection. */
    private function pattern(DriverConnection $raw): string
    {
        if ($this->pattern !== null) {
            return $this->pattern;
        }

        $this->loading = true;
        try {
            $quoted = implode(', ', array_map(static fn (string $c): string => "'" . str_replace("'", "''", $c) . "'", $this->tenantColumns));
            $tables = $raw->query(
                "SELECT DISTINCT table_name FROM information_schema.columns
                  WHERE table_schema = 'public' AND column_name IN ($quoted)",
            )->fetchFirstColumn();
        } catch (Throwable) {
            $tables = [];
        } finally {
            $this->loading = false;
        }

        $tables = array_values(array_filter(array_map('strval', $tables), static fn (string $t): bool => preg_match('/^[a-z_][a-z0-9_]*$/', $t) === 1));
        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $this->pattern = $tables === [] ? '' : '/(?<![\w.])(?:public\.)?"?(' . implode('|', $tables) . ')"?(?!\w)/i';
    }
}
