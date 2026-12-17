<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Integration;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Vortos\Backup\Domain\BackupKind;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\Runtime\BackupRunFailure;
use Vortos\Backup\Runtime\DbalBackupRunFailureLog;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleType;
use Vortos\Backup\Tests\Support\FixedClock;

/** The failure log on a real table, created from the framework's own schema provider. */
final class DbalBackupRunFailureLogTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $provider = require __DIR__ . '/../../Resources/migrations/20261217120000_backup_run_failure.php';
        $schema = new Schema();
        $provider->define($schema);
        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function test_records_a_failure_and_reads_it_back(): void
    {
        $log = $this->log('2026-12-17 05:13:13');
        $schedule = new BackupSchedule('pgbackrest-diff', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '30 2 * * 1-6', BackupScheduleType::PgBackRestDifferential);

        $log->record(BackupRunFailure::of($schedule, new DateTimeImmutable('2026-12-17 02:30:00 UTC'), 5, true, 'pgbackrest backup --repo=1 --type=diff exited 82: WAL segment was not archived before the 60000ms timeout', new DateTimeImmutable('2026-12-17 05:13:13 UTC')));

        $rows = $log->recent(10);
        self::assertCount(1, $rows);
        self::assertSame('pgbackrest-diff', $rows[0]->schedule);
        self::assertSame('pgbackrest_diff', $rows[0]->type);
        self::assertSame('primary', $rows[0]->repository);
        self::assertSame('2026-12-17 02:30:00', $rows[0]->occurrence?->format('Y-m-d H:i:s'));
        self::assertSame(5, $rows[0]->attempt);
        self::assertTrue($rows[0]->gaveUp);
        self::assertStringContainsString('exited 82', $rows[0]->error);
    }

    public function test_rows_older_than_the_window_are_dropped_when_a_new_one_is_written(): void
    {
        $this->log('2026-08-01 00:00:00')->record($this->failure('2026-08-01 00:00:00'));
        $this->log('2026-12-01 00:00:00')->record($this->failure('2026-12-01 00:00:00'));

        $rows = $this->log('2026-12-01 00:00:00')->recent(10);

        self::assertSame(['2026-12-01 00:00:00'], array_map(static fn (BackupRunFailure $f): string => $f->failedAt->format('Y-m-d H:i:s'), $rows));
    }

    public function test_an_overlong_error_is_cut_not_refused(): void
    {
        $failure = new BackupRunFailure('id-1', 's', 'backup', 'primary', null, 1, false, str_repeat('é', 5000), new DateTimeImmutable('2026-12-17 00:00:00 UTC'));
        $this->log('2026-12-17 00:00:00')->record($failure);

        $row = $this->log('2026-12-17 00:00:00')->recent(1)[0];
        self::assertLessThanOrEqual(BackupRunFailure::MAX_ERROR_BYTES, \strlen($row->error));
        self::assertNull($row->occurrence);
        self::assertTrue(mb_check_encoding($row->error, 'UTF-8'));
    }

    private function failure(string $at): BackupRunFailure
    {
        $schedule = new BackupSchedule('pgbackrest-offsite-verify', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 23 * * 3', BackupScheduleType::PgBackRestVerify, PgBackRestRepositoryRole::Offsite);

        return BackupRunFailure::of($schedule, null, 1, false, 'boom', new DateTimeImmutable($at . ' UTC'));
    }

    private function log(string $now): DbalBackupRunFailureLog
    {
        return new DbalBackupRunFailureLog($this->connection, 'vortos_backup_run_failure', new FixedClock(new DateTimeImmutable($now . ' UTC')), 90);
    }
}
