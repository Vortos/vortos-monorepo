<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tests\Unit\Tenant\Scope;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Vortos\PersistenceDbal\Tenant\Scope\TenantScopeConnection;
use Vortos\Tenant\TenantContext;

final class TenantScopeConnectionTest extends TestCase
{
    private RecordingConnection $raw;
    private TenantContext $context;
    private TenantScopeConnection $connection;

    protected function setUp(): void
    {
        $this->raw = new RecordingConnection();
        $this->context = new TenantContext();
        $this->connection = new TenantScopeConnection($this->raw, $this->context);
    }

    public function test_the_first_statement_tells_the_session_its_scope_first(): void
    {
        $this->context->set('org-1');
        $this->connection->query('SELECT 1');

        self::assertSame([
            "SELECT set_config('app.current_tenant', 'org-1', false), set_config('app.tenant_scope', 'tenant', false)",
            'SELECT 1',
        ], $this->raw->sql);
    }

    public function test_an_unchanged_scope_is_not_told_again(): void
    {
        $this->context->set('org-1');
        $this->connection->query('SELECT 1');
        $this->connection->exec('UPDATE t SET a = 1');
        $this->connection->prepare('SELECT 2')->execute();

        self::assertSame(1, $this->raw->setConfigs());
    }

    public function test_system_and_undecided_are_told_apart(): void
    {
        $this->context->runAsSystem(fn () => $this->connection->query('SELECT 1'));
        $this->connection->query('SELECT 2');

        self::assertSame([
            "SELECT set_config('app.current_tenant', '', false), set_config('app.tenant_scope', 'system', false)",
            'SELECT 1',
            "SELECT set_config('app.current_tenant', '', false), set_config('app.tenant_scope', '', false)",
            'SELECT 2',
        ], $this->raw->sql);
    }

    public function test_a_statement_prepared_in_one_scope_runs_in_the_scope_in_force_when_executed(): void
    {
        $this->context->set('org-1');
        $statement = $this->connection->prepare('SELECT * FROM t');
        $this->context->set('org-2');
        $statement->execute();

        self::assertSame("SELECT set_config('app.current_tenant', 'org-2', false), set_config('app.tenant_scope', 'tenant', false)", $this->raw->sql[0]);
    }

    public function test_the_scope_is_told_before_a_transaction_opens(): void
    {
        $this->context->set('org-1');
        $this->connection->beginTransaction();

        self::assertSame(['set_config', 'BEGIN'], array_map(static fn (string $s): string => str_contains($s, 'set_config') ? 'set_config' : $s, $this->raw->sql));
    }

    public function test_a_rollback_makes_it_tell_the_scope_again(): void
    {
        $this->context->set('org-1');
        $this->connection->beginTransaction();
        $this->connection->rollBack();
        $this->connection->query('SELECT 1');

        self::assertSame(2, $this->raw->setConfigs());
    }

    public function test_a_rollback_to_a_savepoint_makes_it_tell_the_scope_again(): void
    {
        $this->context->set('org-1');
        $this->connection->exec('SAVEPOINT a');
        $this->connection->exec('ROLLBACK TO SAVEPOINT a');
        $this->connection->query('SELECT 1');

        self::assertSame(2, $this->raw->setConfigs());
    }

    public function test_a_tenant_id_is_quoted(): void
    {
        $this->context->set("x', true); DROP TABLE t; --");
        $this->connection->query('SELECT 1');

        self::assertStringContainsString("'x'', true); DROP TABLE t; --'", $this->raw->sql[0]);
    }
}

/** @internal */
final class RecordingConnection implements DriverConnection
{
    /** @var list<string> */
    public array $sql = [];

    public function setConfigs(): int
    {
        return \count(array_filter($this->sql, static fn (string $s): bool => str_contains($s, 'set_config')));
    }

    public function prepare(string $sql): Statement
    {
        $sqlLog = &$this->sql;

        return new class ($sql, $sqlLog) implements Statement {
            /** @param list<string> $log */
            public function __construct(private readonly string $sql, private array &$log) {}

            public function bindValue(int|string $param, mixed $value, ParameterType $type): void {}

            public function execute(): Result
            {
                $this->log[] = $this->sql;

                return new EmptyResult();
            }
        };
    }

    public function query(string $sql): Result
    {
        $this->sql[] = $sql;

        return new EmptyResult();
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function exec(string $sql): int|string
    {
        $this->sql[] = $sql;

        return 0;
    }

    public function lastInsertId(): int|string
    {
        return 0;
    }

    public function beginTransaction(): void
    {
        $this->sql[] = 'BEGIN';
    }

    public function commit(): void
    {
        $this->sql[] = 'COMMIT';
    }

    public function rollBack(): void
    {
        $this->sql[] = 'ROLLBACK';
    }

    public function getNativeConnection(): mixed
    {
        return null;
    }

    public function getServerVersion(): string
    {
        return '18.0';
    }
}

/** @internal */
final class EmptyResult implements Result
{
    public function fetchNumeric(): array|false { return false; }
    public function fetchAssociative(): array|false { return false; }
    public function fetchOne(): mixed { return false; }
    public function fetchAllNumeric(): array { return []; }
    public function fetchAllAssociative(): array { return []; }
    public function fetchFirstColumn(): array { return []; }
    public function rowCount(): int|string { return 0; }
    public function columnCount(): int { return 0; }
    public function getColumnName(int $index): string { return ''; }
    public function free(): void {}
}
