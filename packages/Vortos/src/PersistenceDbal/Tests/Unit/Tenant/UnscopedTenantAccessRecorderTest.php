<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tests\Unit\Tenant;

use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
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

    private function recorder(bool $enabled = true): UnscopedTenantAccessRecorder
    {
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            public function __construct(private array &$logged) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $message, $context];
            }
        };

        $recorder = new UnscopedTenantAccessRecorder($this->tenant, $logger, enabled: $enabled);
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
}
