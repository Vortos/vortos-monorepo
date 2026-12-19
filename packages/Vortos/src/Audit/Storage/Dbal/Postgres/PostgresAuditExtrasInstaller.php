<?php

declare(strict_types=1);

namespace Vortos\Audit\Storage\Dbal\Postgres;

use Doctrine\DBAL\Connection;
use Vortos\Tenant\Rls\UndecidedScope;
use Vortos\Audit\Query\Dbal\DbalAuditQueryReader;
use Vortos\Audit\Search\PostgresFtsSearchIndex;

/**
 * Installs the Postgres-only audit extras the portable Schema-diff migration seam cannot
 * express: the full-text-search GIN index, the impersonation partial index, and
 * row-level-security tenant isolation.
 *
 * Every operation is idempotent (IF [NOT] EXISTS / DROP-then-CREATE), so the deploy can run
 * it every time. RLS reads the session's tenant settings, which the persistence layer keeps equal
 * to the TenantContext: a tenant session is confined to its tenant's rows; system scope (the async
 * write path, platform reads) crosses tenants; an undecided session gets what config/tenant.php
 * says ({@see UndecidedScope}).
 */
final class PostgresAuditExtrasInstaller
{
    public const POLICY_NAME = 'audit_tenant_isolation';

    public function __construct(
        private readonly Connection     $connection,
        private readonly string         $table = 'vortos_audit_events',
        private readonly UndecidedScope $undecided = UndecidedScope::Allow,
    ) {}

    /** Create the expression GIN index that turns full-text `search` from a scan into a probe. */
    public function installFtsIndex(): void
    {
        // CREATE INDEX names are NOT schema-qualified (the index inherits the table's schema),
        // so derive an UNqualified name from a possibly schema-qualified table ('vortos.audit_events').
        $this->connection->executeStatement(
            "CREATE INDEX IF NOT EXISTS {$this->indexName()} ON {$this->table} USING gin (" . PostgresFtsSearchIndex::DOCUMENT_SQL . ')',
        );
    }

    /**
     * Partial index for the "impersonations only" filter.
     *
     * `actor` is a portable text column, so the filter is a `LIKE '%"on_behalf_of":{%'` —
     * unindexable by a btree. A PARTIAL index whose predicate is that same LIKE turns it into
     * an index-only scan: impersonated rows are a rounding error of the trail, so the index is
     * tiny and the planner can serve the console's ordered page straight out of it. The
     * predicate text must match {@see DbalAuditQueryReader::IMPERSONATED_LIKE} byte for byte or
     * Postgres will refuse to use the index.
     */
    public function installImpersonationIndex(): void
    {
        $this->connection->executeStatement(
            "CREATE INDEX IF NOT EXISTS {$this->impersonationIndexName()} ON {$this->table} (occurred_at DESC, id DESC)"
            . " WHERE actor LIKE '" . DbalAuditQueryReader::IMPERSONATED_LIKE . "'",
        );
    }

    public function dropImpersonationIndex(): void
    {
        $this->connection->executeStatement('DROP INDEX IF EXISTS ' . $this->qualify($this->impersonationIndexName()));
    }

    public function dropFtsIndex(): void
    {
        // DROP INDEX resolves the index in its own schema, so qualify with the table's schema.
        $this->connection->executeStatement('DROP INDEX IF EXISTS ' . $this->qualify($this->indexName()));
    }

    /** Bare (unqualified) index name, for CREATE INDEX. */
    private function indexName(): string
    {
        return $this->bareTable() . '_fts_gin';
    }

    /** Bare (unqualified) name of the impersonation partial index, for CREATE INDEX. */
    private function impersonationIndexName(): string
    {
        return $this->bareTable() . '_impersonated';
    }

    private function bareTable(): string
    {
        return str_contains($this->table, '.') ? substr((string) strrchr($this->table, '.'), 1) : $this->table;
    }

    /** Schema-qualify an index name (indexes live in their table's schema), for DROP INDEX. */
    private function qualify(string $indexName): string
    {
        $schema = str_contains($this->table, '.') ? substr($this->table, 0, (int) strrpos($this->table, '.')) : null;
        return ($schema !== null ? $schema . '.' : '') . $indexName;
    }

    /** Enable + FORCE row-level security and (re)create the tenant-isolation policy. */
    public function enableRls(): void
    {
        // A tenant session reads and writes its own tenant's events; system scope (the ingesting
        // worker, the platform console) every tenant's; an undecided session what config/tenant.php
        // says. One transaction, so the table is never left between policies.
        $predicate = $this->undecided->predicate('tenant_id');

        $this->connection->transactional(function (Connection $connection) use ($predicate): void {
            $connection->executeStatement("ALTER TABLE {$this->table} ENABLE ROW LEVEL SECURITY");
            // FORCE so the policy also applies to the table owner (the app's DB role usually owns it).
            $connection->executeStatement("ALTER TABLE {$this->table} FORCE ROW LEVEL SECURITY");
            $connection->executeStatement('DROP POLICY IF EXISTS ' . self::POLICY_NAME . " ON {$this->table}");
            $connection->executeStatement(
                'CREATE POLICY ' . self::POLICY_NAME . " ON {$this->table} USING {$predicate} WITH CHECK {$predicate}",
            );
        });
    }

    public function disableRls(): void
    {
        $this->connection->executeStatement('DROP POLICY IF EXISTS ' . self::POLICY_NAME . " ON {$this->table}");
        $this->connection->executeStatement("ALTER TABLE {$this->table} NO FORCE ROW LEVEL SECURITY");
        $this->connection->executeStatement("ALTER TABLE {$this->table} DISABLE ROW LEVEL SECURITY");
    }
}
