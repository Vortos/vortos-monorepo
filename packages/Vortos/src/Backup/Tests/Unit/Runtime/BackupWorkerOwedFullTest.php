<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Vortos\Backup\Domain\BackupKind;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\DR\ArchiverStatus;
use Vortos\Backup\DR\ArchiverStatusReaderInterface;
use Vortos\Backup\Health\WalFileSizeResolverInterface;
use Vortos\Backup\PgBackRest\ArchiveQueueWatch;
use Vortos\Backup\PgBackRest\PgBackRestClient;
use Vortos\Backup\PgBackRest\PgBackRestRepository;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\Runtime\BackupLifecycleRunnerInterface;
use Vortos\Backup\Runtime\BackupRunFailure;
use Vortos\Backup\Runtime\BackupRunFailureLogInterface;
use Vortos\Backup\Runtime\BackupWorker;
use Vortos\Backup\Runtime\InMemoryScheduleStateStore;
use Vortos\Backup\Runtime\LifecycleOutcome;
use Vortos\Backup\Runtime\ScheduleState;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleRegistry;
use Vortos\Backup\Schedule\BackupScheduleType;
use Vortos\Backup\Tests\Support\CollectingEventSink;
use Vortos\Backup\Tests\Support\FakePgBackRestExecutor;
use Vortos\Backup\Tests\Support\FixedClock;
use Vortos\Backup\Tests\Support\PgBackRestInfoFixture;

/**
 * After pgBackRest dropped WAL it could not archive, the worker owes a full backup of each repository and
 * takes it as soon as archiving works again, ahead of the regular schedules.
 */
final class BackupWorkerOwedFullTest extends TestCase
{
    private const DROPPED_AT = '2026-12-17 09:00:00';
    private const NOW = '2026-12-17 10:00:00';

    private InMemoryScheduleStateStore $state;
    private bool $archivingFails = false;

    protected function setUp(): void
    {
        $this->state = new InMemoryScheduleStateStore();
        // The regular schedules are not due, so only owed fulls can run in these ticks.
        foreach (['pgbackrest-full', 'pgbackrest-offsite-full'] as $name) {
            $this->state->put($name, new ScheduleState(lastFiredAt: new DateTimeImmutable(self::NOW)));
        }
    }

    public function testTheOwedFullOfEachRepositoryRunsThroughItsOwnFullScheduleOnceArchivingWorks(): void
    {
        $watch = $this->owing(PgBackRestRepositoryRole::Primary, PgBackRestRepositoryRole::Offsite);
        $runner = new OwedFullRunner();

        $log = $this->worker($runner, $watch)->tick(new DateTimeImmutable(self::NOW));

        self::assertSame(['pgbackrest-full', 'pgbackrest-offsite-full'], $runner->ran);
        // The drop time is the occurrence: a full taken since (the weekly one) settles the debt without another.
        self::assertEquals([new DateTimeImmutable(self::DROPPED_AT), new DateTimeImmutable(self::DROPPED_AT)], $runner->occurrences);
        self::assertStringStartsWith('full after dropped WAL: ', $log[0]['result']);
        foreach (PgBackRestRepositoryRole::cases() as $role) {
            self::assertNull($watch->owedState($role)->lastFiredAt);
        }
    }

    public function testNothingIsTakenWhileArchivingStillFails(): void
    {
        $this->archivingFails = true;
        $watch = $this->owing(PgBackRestRepositoryRole::Primary);
        $runner = new OwedFullRunner();

        $this->worker($runner, $watch)->tick(new DateTimeImmutable(self::NOW));

        self::assertSame([], $runner->ran);
        self::assertNotNull($watch->owedState(PgBackRestRepositoryRole::Primary)->lastFiredAt);
    }

    public function testAFailedOwedFullStaysOwedBacksOffAndIsRecorded(): void
    {
        $watch = $this->owing(PgBackRestRepositoryRole::Primary);
        $runner = new OwedFullRunner(fail: true);
        $failures = new OwedFullFailureLog();
        $worker = $this->worker($runner, $watch, $failures);

        $worker->tick(new DateTimeImmutable(self::NOW));
        $worker->tick(new DateTimeImmutable('2026-12-17 10:00:10'));

        self::assertCount(1, $runner->ran, 'the second tick is inside the back-off window');
        $owed = $watch->owedState(PgBackRestRepositoryRole::Primary);
        self::assertEquals(new DateTimeImmutable(self::DROPPED_AT), $owed->lastFiredAt);
        self::assertSame(1, $owed->consecutiveFailures);
        self::assertCount(1, $failures->rows);
        self::assertStringContainsString('full owed after dropped WAL: repository unreachable', $failures->rows[0]->error);
    }

    public function testADebtForARepositoryWithNoFullScheduleIsSettledRatherThanKeptForever(): void
    {
        $watch = $this->owing(PgBackRestRepositoryRole::Offsite);
        $runner = new OwedFullRunner();

        $this->worker($runner, $watch, schedules: [$this->full('pgbackrest-full', PgBackRestRepositoryRole::Primary)])->tick(new DateTimeImmutable(self::NOW));

        self::assertSame([], $runner->ran);
        self::assertNull($watch->owedState(PgBackRestRepositoryRole::Offsite)->lastFiredAt);
    }

    private function owing(PgBackRestRepositoryRole ...$roles): ArchiveQueueWatch
    {
        $watch = $this->watch();
        foreach ($roles as $role) {
            $watch->putOwedState($role, new ScheduleState(lastFiredAt: new DateTimeImmutable(self::DROPPED_AT)));
        }

        return $watch;
    }

    /** @param list<BackupSchedule>|null $schedules */
    private function worker(OwedFullRunner $runner, ArchiveQueueWatch $watch, ?OwedFullFailureLog $failures = null, ?array $schedules = null): BackupWorker
    {
        return new BackupWorker(
            $schedules ?? [
                $this->full('pgbackrest-full', PgBackRestRepositoryRole::Primary),
                $this->full('pgbackrest-offsite-full', PgBackRestRepositoryRole::Offsite),
            ],
            $runner,
            $this->state,
            $this->clock(),
            baseBackoffSeconds: 30,
            failures: $failures,
            archiveQueue: $watch,
        );
    }

    private function full(string $name, PgBackRestRepositoryRole $role): BackupSchedule
    {
        return new BackupSchedule($name, DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 2 * * 0', BackupScheduleType::PgBackRestFull, $role);
    }

    private function watch(): ArchiveQueueWatch
    {
        $executor = new FakePgBackRestExecutor();
        $executor->answerInfo(PgBackRestInfoFixture::production()->json());
        $reader = new class (fn (): ArchiverStatus => $this->archiverStatus()) implements ArchiverStatusReaderInterface {
            /** @param \Closure(): ArchiverStatus $current */
            public function __construct(private \Closure $current) {}
            public function read(): ArchiverStatus { return ($this->current)(); }
        };
        $segments = new class implements WalFileSizeResolverInterface {
            public function segmentBytes(): int { return 2 << 20; }
        };

        return new ArchiveQueueWatch(
            $reader,
            $segments,
            100 << 20,
            new PgBackRestRepositoryInspector(
                new PgBackRestClient($executor, new PgBackRestRepository('sqoura', 'write_db', '/opt/vortos/pgbackrest.env')),
                new BackupScheduleRegistry([]),
                $reader,
                $segments,
                new FixedClock(new DateTimeImmutable(self::NOW)),
            ),
            $this->state,
            'production',
            new CollectingEventSink(),
        );
    }

    /** The repository keeps up (nothing waiting) unless archiving is set to fail. */
    private function archiverStatus(): ArchiverStatus
    {
        return new ArchiverStatus(
            '0000000100000015000003CB',
            new DateTimeImmutable('2026-12-17 09:59:00'),
            $this->archivingFails ? '0000000100000015000003CC' : null,
            $this->archivingFails ? new DateTimeImmutable('2026-12-17 09:59:30') : null,
            '0000000100000015000003CC',
        );
    }

    private function clock(): ClockInterface
    {
        return new FixedClock(new DateTimeImmutable(self::NOW));
    }
}

/** @internal */
final class OwedFullRunner implements BackupLifecycleRunnerInterface
{
    /** @var list<string> */
    public array $ran = [];
    /** @var list<?DateTimeImmutable> */
    public array $occurrences = [];

    public function __construct(private readonly bool $fail = false) {}

    public function execute(BackupSchedule $schedule, ?DateTimeImmutable $occurrence = null): LifecycleOutcome
    {
        $this->ran[] = $schedule->name;
        $this->occurrences[] = $occurrence;
        if ($this->fail) {
            throw new \RuntimeException('repository unreachable');
        }

        return LifecycleOutcome::completed('pgBackRest full 20261217-100000F stored');
    }
}

/** @internal */
final class OwedFullFailureLog implements BackupRunFailureLogInterface
{
    /** @var list<BackupRunFailure> */
    public array $rows = [];

    public function record(BackupRunFailure $failure): void
    {
        $this->rows[] = $failure;
    }

    public function recent(int $limit, ?DateTimeImmutable $since = null): array
    {
        return array_reverse($this->rows);
    }
}
