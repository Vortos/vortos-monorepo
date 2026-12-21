<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tests\Unit\Tenant;

use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessListener;
use Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessRecorder;
use Vortos\Tenant\TenantContext;

final class UnscopedTenantAccessRecorderTest extends TestCase
{
    private TenantContext $tenant;

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    private DriverConnection $raw;

    protected function setUp(): void
    {
        $this->tenant = new TenantContext();
        $this->logged = [];
        $this->raw = new class implements DriverConnection {
            public int $catalogReads = 0;

            public function prepare(string $sql): Statement { throw new \LogicException('unused'); }
            public function query(string $sql): Result
            {
                $this->catalogReads++;

                return new ArrayResult(['table_name'], [['forms'], ['form_versions'], ['entries']]);
            }
            public function quote(string $value): string { return "'" . $value . "'"; }
            public function exec(string $sql): int|string { return 0; }
            public function lastInsertId(): int|string { return 0; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack(): void {}
            public function getNativeConnection() { return null; }
            public function getServerVersion(): string { return '18'; }
        };
    }

    /** @param iterable<\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessListener> $listeners */
    private function recorder(bool $enabled = true, iterable $listeners = []): UnscopedTenantAccessRecorder
    {
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            public function __construct(private array &$logged) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $message, $context];
            }
        };

        $recorder = new UnscopedTenantAccessRecorder($this->tenant, $logger, enabled: $enabled, listeners: $listeners);
        $recorder->enter('GET /api/public/forms/{id}');

        return $recorder;
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_map(static fn (array $l): string => $l[1]['table'] . ':' . $l[1]['verb'], $this->logged);
    }

    public function test_an_unscoped_read_names_the_tables_and_the_entry_point_once(): void
    {
        $recorder = $this->recorder();
        $sql = 'SELECT f.id FROM forms f JOIN public.form_versions v ON v.form_id = f.id WHERE f.id = ?';

        $recorder->observe($this->raw, $sql);
        $recorder->observe($this->raw, $sql);

        self::assertSame(['forms:select', 'form_versions:select'], $this->tables());
        self::assertSame('GET /api/public/forms/{id}', $this->logged[0][1]['entry']);
        self::assertSame(1, $this->raw->catalogReads, 'the tenant tables are read once per process');
    }

    public function test_a_tenant_or_an_explicit_system_scope_is_not_recorded(): void
    {
        $recorder = $this->recorder();

        $this->tenant->runAs('org-1', fn () => $recorder->observe($this->raw, 'SELECT * FROM forms'));
        $this->tenant->runAsSystem(fn () => $recorder->observe($this->raw, 'UPDATE entries SET x = 1'));

        self::assertSame([], $this->logged);
    }

    public function test_columns_and_longer_names_are_not_tables(): void
    {
        $this->recorder()->observe($this->raw, 'SELECT forms_count, entries_total FROM stats WHERE x.forms = 1');

        self::assertSame([], $this->logged);
    }

    public function test_nothing_is_read_or_recorded_when_off(): void
    {
        $this->recorder(enabled: false)->observe($this->raw, 'DELETE FROM entries');

        self::assertSame([], $this->logged);
        self::assertSame(0, $this->raw->catalogReads);
    }

    public function test_no_sql_text_or_values_are_logged(): void
    {
        $this->recorder()->observe($this->raw, "INSERT INTO entries (id, email) VALUES ('1', 'someone@example.com')");

        self::assertSame(['tenancy_audit', 'entry', 'table', 'verb'], array_keys($this->logged[0][1]));
        self::assertStringNotContainsString('example.com', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_what_an_entry_point_reached_is_kept_for_a_test_suite_and_forgotten_on_reset(): void
    {
        $recorder = $this->recorder();
        $recorder->observe($this->raw, 'SELECT * FROM forms WHERE id = ?');
        $recorder->observe($this->raw, 'SELECT * FROM forms WHERE id = ?');

        self::assertSame([['entry' => 'GET /api/public/forms/{id}', 'table' => 'forms', 'verb' => 'select']], $recorder->recorded());

        $recorder->reset();
        self::assertSame([], $recorder->recorded());

        $recorder->observe($this->raw, 'SELECT * FROM forms WHERE id = ?');
        self::assertCount(1, $recorder->recorded(), 'after a reset the same use is recorded again');
    }

    public function test_use_outside_an_entry_point_is_logged_but_not_kept(): void
    {
        $recorder = $this->recorder();
        $recorder->enter('unknown');
        $recorder->observe($this->raw, 'DELETE FROM entries WHERE id = ?');

        self::assertSame(['entries:delete'], $this->tables());
        self::assertSame([], $recorder->recorded());
    }

    public function test_listeners_are_told_once_and_a_failing_listener_does_not_fail_the_statement(): void
    {
        $told = new \ArrayObject();
        $listener = new class ($told) implements UnscopedTenantAccessListener {
            public function __construct(private \ArrayObject $told) {}

            public function unscopedTenantAccess(string $entry, string $table, string $verb): void
            {
                $this->told[] = "$entry|$table|$verb";
            }
        };
        $broken = new class implements UnscopedTenantAccessListener {
            public function unscopedTenantAccess(string $entry, string $table, string $verb): void
            {
                throw new \RuntimeException('metrics down');
            }
        };

        $recorder = $this->recorder(listeners: [$broken, $listener]);
        $recorder->observe($this->raw, 'UPDATE entries SET x = 1');
        $recorder->observe($this->raw, 'UPDATE entries SET x = 1');

        self::assertSame(['GET /api/public/forms/{id}|entries|update'], $told->getArrayCopy());
    }

    public function test_a_scoped_use_tells_no_listener_and_is_not_kept(): void
    {
        $told = new \ArrayObject();
        $listener = new class ($told) implements UnscopedTenantAccessListener {
            public function __construct(private \ArrayObject $told) {}

            public function unscopedTenantAccess(string $entry, string $table, string $verb): void
            {
                $this->told[] = $table;
            }
        };
        $recorder = $this->recorder(listeners: [$listener]);
        $this->tenant->runAsSystem(fn () => $recorder->observe($this->raw, 'SELECT * FROM forms'));

        self::assertSame([], $told->getArrayCopy());
        self::assertSame([], $recorder->recorded());
    }
}
