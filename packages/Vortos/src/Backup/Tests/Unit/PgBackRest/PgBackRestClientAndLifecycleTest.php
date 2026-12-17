<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\PgBackRest;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Vortos\Backup\Domain\BackupKind;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\DR\RecoveryObjectives;
use Vortos\Backup\Drill\Container\ExecResult;
use Vortos\Backup\Health\WalFileSizeResolverInterface;
use Vortos\Backup\PgBackRest\PgBackRestClient;
use Vortos\Backup\PgBackRest\PgBackRestCommandFailedException;
use Vortos\Backup\PgBackRest\PgBackRestDrill;
use Vortos\Backup\PgBackRest\PgBackRestLifecycle;
use Vortos\Backup\PgBackRest\PgBackRestOffsite;
use Vortos\Backup\PgBackRest\PgBackRestRepository;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\PgBackRest\PgBackRestVerifyScope;
use Vortos\Backup\PgBackRest\PromotedServerProbeInterface;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleType;
use Vortos\Backup\Tests\Support\CollectingEventSink;
use Vortos\Backup\Tests\Support\FakePgBackRestExecutor;
use Vortos\Backup\Tests\Support\FixedClock;
use Vortos\Backup\Tests\Support\InMemoryDrillReportStore;
use Vortos\Backup\Tests\Support\PgBackRestInfoFixture;
use Vortos\Backup\Tests\Support\RecordingContainerRuntime;

final class PgBackRestClientAndLifecycleTest extends TestCase
{
    private FakePgBackRestExecutor $executor;

    protected function setUp(): void
    {
        $this->executor = new FakePgBackRestExecutor();
        $this->executor->answerInfo(PgBackRestInfoFixture::production()
            ->withBackup('20261012-151549F_20261013-020000D', 'diff', 1791892800, 1791892810, '0000000100000015000004C4')
            ->json());
        $this->executor->answers['verify'] = new ExecResult(0, self::VERIFY_OK, '');
    }

    /** pgBackRest 2.59 `verify --output=text --verbose` for a healthy repository (format from its own verifyTest.c). */
    private const VERIFY_OK = <<<'TXT'
        P00   INFO: verify command begin 2.59.1: --output=text --repo1-s3-key=<redacted> --stanza=sqoura --verbose
        stanza: sqoura
        status: ok
          archiveId: 18-1, total WAL checked: 412, total valid WAL: 412
            missing: 0, checksum invalid: 0, size invalid: 0, other: 0
          backup: 20261012-151549F, status: valid, total files checked: 1290, total valid files: 1290
            missing: 0, checksum invalid: 0, size invalid: 0, other: 0
          backup: 20261012-151549F_20261013-020000D, status: valid, total files checked: 1290, total valid files: 1290
            missing: 0, checksum invalid: 0, size invalid: 0, other: 0
        P00   INFO: verify command end: completed successfully
        TXT;

    public function testTheWorkerTakesTheDeclaredBackupTypeAndReportsWhatTheRepositoryHolds(): void
    {
        $outcome = $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestDifferential));

        self::assertSame([['backup', '--type=diff'], ['info', '--output=json']], $this->executor->calls);
        self::assertStringContainsString('pgBackRest diff 20261012-151549F_20261013-020000D stored', $outcome->summary);
        self::assertStringContainsString('49.8 MiB added to the repository', $outcome->summary);
    }

    /** 2026-11-15: the full landed, the read-back failed, the retry took a second full four minutes later. */
    public function testARetryFindsThisOccurrencesBackupAlreadyStoredAndDoesNotTakeAnother(): void
    {
        // The fixture's diff started 2026-10-13 02:00:00 UTC (1791892800).
        $outcome = $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestDifferential), new DateTimeImmutable('2026-10-13 02:00:00 UTC'));

        self::assertSame([['info', '--output=json']], $this->executor->calls, 'no second backup');
        self::assertStringContainsString('already stored for the 2026-10-13 02:00 occurrence; not taken again', $outcome->summary);
    }

    public function testAFullIsTakenWhenOnlyAnOlderFullOrADifferentialExists(): void
    {
        // A differential since the occurrence does not answer for a full. (The fake repository still lists
        // the diff as newest afterwards, so the read-back refuses; the calls are what this test is about.)
        try {
            $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestFull), new DateTimeImmutable('2026-10-13 01:00:00 UTC'));
        } catch (\RuntimeException) {
        }

        self::assertSame([['info', '--output=json'], ['backup', '--type=full'], ['info', '--output=json']], $this->executor->calls);
    }

    public function testABackupOlderThanTheOccurrenceDoesNotCount(): void
    {
        $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestDifferential), new DateTimeImmutable('2026-10-14 02:00:00 UTC'));

        self::assertSame([['info', '--output=json'], ['backup', '--type=diff'], ['info', '--output=json']], $this->executor->calls);
    }

    public function testAFirstDifferentialPromotedToAFullIsStillTheBackupAskedFor(): void
    {
        $this->executor->answerInfo(PgBackRestInfoFixture::production()->json());

        self::assertStringContainsString('pgBackRest full', $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestDifferential))->summary);
    }

    public function testAFailingCommandThrowsWithPgBackRestsRedactedExplanation(): void
    {
        $this->executor->answers['backup'] = new ExecResult(56, '', "P00   INFO: backup command begin 2.59.1: --repo1-s3-key=<redacted>\nP00  ERROR: [056]: unable to find primary cluster - cannot proceed\n");

        try {
            $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestFull));
            self::fail('a failed backup must throw so the worker retries and the dead-man pages');
        } catch (PgBackRestCommandFailedException $e) {
            self::assertStringContainsString('pgbackrest backup --type=full exited 56', $e->getMessage());
            self::assertStringContainsString('ERROR: [056]: unable to find primary cluster', $e->getMessage());
        }
    }

    public function testVerifyRunsTheRepositoryVerifyAndReportsWhatItChecked(): void
    {
        $outcome = $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestVerify));

        self::assertSame([['verify', '--output=text', '--verbose']], $this->executor->calls);
        self::assertStringContainsString('repository in full verified against its checksums (2580 backup files, 412 WAL files)', $outcome->summary);
    }

    /**
     * The 2026-12-17 false pass: B2 refused every read with a 403, pgBackRest could not load backup.info,
     * printed `status: error` and exited 0 — and the worker logged "verified against its checksums".
     */
    public function testAnUnreadableRepositoryIsAFailureEvenThoughVerifyExitsZero(): void
    {
        $this->executor->answers['verify'] = new ExecResult(0, "stanza: sqoura\nstatus: error\n  No usable backup.info file\n  No usable archive.info file\n", '');

        $this->expectException(PgBackRestCommandFailedException::class);
        $this->expectExceptionMessage('reported status "error"');
        $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestVerify));
    }

    /** @return iterable<string, array{string, string}> */
    public static function verifyOutputsThatAreNotAPass(): iterable
    {
        yield 'no output at all (verify prints nothing without --verbose when it passes)' => ['', 'printed no status line'];
        yield 'ok, but nothing was in the repository' => ["stanza: sqoura\nstatus: ok\n  archiveId: none found\n  backup: none found\n", 'found no backup to check'];
        yield 'a backup with bad files' => ["stanza: sqoura\nstatus: ok\n  archiveId: 18-1, total WAL checked: 3, total valid WAL: 3\n  backup: 20261012-151549F, status: invalid, total files checked: 10, total valid files: 9\n  backup: 20261013-151549F, status: valid, total files checked: 10, total valid files: 10\n", 'lists backup 20261012-151549F as "invalid"'];
        yield 'missing WAL' => ["stanza: sqoura\nstatus: ok\n  archiveId: 18-1, total WAL checked: 3, total valid WAL: 2\n  backup: 20261012-151549F, status: valid, total files checked: 10, total valid files: 10\n", 'found 2 of 3 WAL files valid'];
        yield 'no WAL checked' => ["stanza: sqoura\nstatus: ok\n  backup: 20261012-151549F, status: valid, total files checked: 10, total valid files: 10\n", 'checked no WAL'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('verifyOutputsThatAreNotAPass')]
    public function testAVerifyPassesOnlyOnPositiveEvidence(string $stdout, string $reason): void
    {
        $this->executor->answers['verify'] = new ExecResult(0, $stdout, '');

        $this->expectException(PgBackRestCommandFailedException::class);
        $this->expectExceptionMessage($reason);
        $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestVerify));
    }

    public function testANewestBackupVerifyChecksOnlyThatBackupSet(): void
    {
        $offsite = new PgBackRestOffsite(2, 'acme-pgbackrest-offsite', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004', 21);
        $schedule = new BackupSchedule('v', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 23 * * 3', BackupScheduleType::PgBackRestVerify, PgBackRestRepositoryRole::Offsite, PgBackRestVerifyScope::NewestBackup);

        $outcome = $this->lifecycle($offsite)->execute($schedule);

        self::assertSame([
            ['info', '--repo=2', '--output=json'],
            ['verify', '--repo=2', '--set=20261012-151549F_20261013-020000D', '--output=text', '--verbose'],
        ], $this->executor->calls);
        self::assertStringContainsString('off', $outcome->summary);
        self::assertStringContainsString('backup 20261012-151549F_20261013-020000D verified', $outcome->summary);
    }

    public function testANewestBackupVerifyFailsWhenThatBackupIsNotListedValid(): void
    {
        $offsite = new PgBackRestOffsite(2, 'acme-pgbackrest-offsite', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004', 21);
        $schedule = new BackupSchedule('v', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 23 * * 3', BackupScheduleType::PgBackRestVerify, PgBackRestRepositoryRole::Offsite, PgBackRestVerifyScope::NewestBackup);
        $this->executor->answers['verify'] = new ExecResult(0, "stanza: sqoura\nstatus: ok\n  archiveId: 18-1, total WAL checked: 3, total valid WAL: 3\n  backup: 20261012-151549F, status: valid, total files checked: 10, total valid files: 10\n", '');

        $this->expectExceptionMessage('was asked for backup 20261012-151549F_20261013-020000D but did not list it as valid');
        $this->lifecycle($offsite)->execute($schedule);
    }

    public function testOnlyAVerifyScheduleTakesAVerifyScope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BackupSchedule('b', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 2 * * *', BackupScheduleType::PgBackRestFull, PgBackRestRepositoryRole::Primary, PgBackRestVerifyScope::NewestBackup);
    }

    public function testAFailedDrillThrowsSoTheWorkerRetriesAndPages(): void
    {
        $this->executor->answerInfo(PgBackRestInfoFixture::production()->withStatus(2, 'no valid backups')->json());

        $this->expectExceptionMessage('pgBackRest restore drill did not pass (outcome=failed: the repository reports status 2: no valid backups)');
        $this->lifecycle()->execute($this->schedule(BackupScheduleType::PgBackRestDrill));
    }

    public function testRefusesASchedulesThatIsNotPgBackRest(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->lifecycle()->execute($this->schedule(BackupScheduleType::Backup));
    }

    public function testNeverPassesASecretOnTheCommandLine(): void
    {
        $client = new PgBackRestClient($this->executor, new PgBackRestRepository('sqoura', 'write_db', '/opt/vortos/pgbackrest.env'));
        $client->backup(\Vortos\Backup\PgBackRest\PgBackRestBackupType::Full);
        $client->verify();
        $client->check();
        $client->info();

        foreach ($this->executor->calls as $arguments) {
            self::assertSame([], preg_grep('/key|secret|pass|cipher/i', $arguments) ?: [], implode(' ', $arguments));
        }
    }

    public function testAnOffsiteScheduleBacksUpVerifiesAndReadsTheOffsiteRepositoryOnly(): void
    {
        $offsite = new PgBackRestOffsite(2, 'acme-pgbackrest-offsite', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004', 21);
        $this->executor->answerInfo(PgBackRestInfoFixture::production()->json());

        $outcome = $this->lifecycle($offsite)->execute($this->schedule(BackupScheduleType::PgBackRestFull, PgBackRestRepositoryRole::Offsite));
        $this->lifecycle($offsite)->execute($this->schedule(BackupScheduleType::PgBackRestVerify, PgBackRestRepositoryRole::Offsite));

        self::assertSame([['backup', '--repo=2', '--type=full'], ['info', '--repo=2', '--output=json'], ['verify', '--repo=2', '--output=text', '--verbose']], $this->executor->calls);
        self::assertStringContainsString('pgBackRest off-site full', $outcome->summary);
    }

    public function testWithAnOffsiteCopyDeclaredPrimarySchedulesNameThePrimary(): void
    {
        $offsite = new PgBackRestOffsite(2, 'acme-pgbackrest-offsite', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004', 21);

        $this->lifecycle($offsite)->execute($this->schedule(BackupScheduleType::PgBackRestDifferential));

        // Unnamed, `info` would report both copies as one and `backup` would pick repo1 implicitly.
        self::assertSame([['backup', '--repo=1', '--type=diff'], ['info', '--repo=1', '--output=json']], $this->executor->calls);
    }

    public function testOnlyAPgBackRestScheduleCanTargetTheOffsiteRepository(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BackupSchedule('dump', DatabaseEngine::Postgres, BackupKind::LogicalFull, 'production', '0 2 * * *', BackupScheduleType::Backup, PgBackRestRepositoryRole::Offsite);
    }

    private function lifecycle(?PgBackRestOffsite $offsite = null): PgBackRestLifecycle
    {
        $repository = new PgBackRestRepository('sqoura', 'write_db', '/opt/vortos/pgbackrest.env', offsite: $offsite);
        $client = new PgBackRestClient($this->executor, $repository);

        return new PgBackRestLifecycle($client, new PgBackRestDrill(
            $client,
            new RecordingContainerRuntime(),
            new class implements PromotedServerProbeInterface {
                public function promotedReplayLsn(array $connection): ?string { return null; }
            },
            DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => 'db', 'user' => 'u', 'password' => 'p', 'dbname' => 'd']),
            new class implements WalFileSizeResolverInterface {
                public function segmentBytes(): int { return 2 << 20; }
            },
            new InMemoryDrillReportStore(),
            new CollectingEventSink(),
            new FixedClock(new DateTimeImmutable('2026-10-13 01:00:00')),
            new RecoveryObjectives(300, 1800),
            timeoutSeconds: 60,
            pollMicroseconds: 0,
        ));
    }

    private function schedule(BackupScheduleType $type, PgBackRestRepositoryRole $role = PgBackRestRepositoryRole::Primary): BackupSchedule
    {
        return new BackupSchedule('s', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 2 * * *', $type, $role);
    }
}
