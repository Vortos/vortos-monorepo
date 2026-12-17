<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\PgBackRest;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vortos\Backup\Domain\BackupKind;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\DR\ArchiverStatus;
use Vortos\Backup\DR\ArchiverStatusReaderInterface;
use Vortos\Backup\Event\BackupEvent;
use Vortos\Backup\Event\BackupEventSeverity;
use Vortos\Backup\Health\WalFileSizeResolverInterface;
use Vortos\Backup\PgBackRest\ArchiveQueueWatch;
use Vortos\Backup\PgBackRest\PgBackRestClient;
use Vortos\Backup\PgBackRest\PgBackRestRepository;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\Runtime\InMemoryScheduleStateStore;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleRegistry;
use Vortos\Backup\Schedule\BackupScheduleType;
use Vortos\Backup\Tests\Support\CollectingEventSink;
use Vortos\Backup\Tests\Support\FakePgBackRestExecutor;
use Vortos\Backup\Tests\Support\FixedClock;
use Vortos\Backup\Tests\Support\PgBackRestInfoFixture;

/**
 * 2 MiB segments and a 100 MiB queue: 50 segments fill it, so 25 waiting is 50 %.
 * The repository's archive ends at ...15000003CB (the production fixture).
 */
final class ArchiveQueueWatchTest extends TestCase
{
    private const SEGMENT = 2 << 20;
    private const QUEUE_MAX = 100 << 20;
    private const REPO_ARCHIVE_MAX = '0000000100000015000003CB';

    private FakePgBackRestExecutor $executor;
    private CollectingEventSink $events;
    private InMemoryScheduleStateStore $state;
    private ArchiverStatus $status;

    protected function setUp(): void
    {
        $this->executor = new FakePgBackRestExecutor();
        $this->executor->answerInfo(PgBackRestInfoFixture::production()->json());
        $this->events = new CollectingEventSink();
        $this->state = new InMemoryScheduleStateStore();
        $this->waiting(0);
    }

    public function testWarnsOncePerLevelOnTheWayUpAndCriticalAt90(): void
    {
        $watch = $this->watch();

        foreach ([10, 25, 30, 38, 45, 46] as $segments) {
            $this->waiting($segments, failing: true);
            $watch->observe($this->now());
        }

        self::assertSame(
            [BackupEvent::TYPE_ARCHIVE_QUEUE_FILLING, BackupEvent::TYPE_ARCHIVE_QUEUE_FILLING, BackupEvent::TYPE_ARCHIVE_QUEUE_FILLING],
            $this->events->types(),
        );
        self::assertSame(['level-50', 'level-75', 'level-90'], array_map(static fn (BackupEvent $e): ?string => $e->scope, $this->events->events));
        self::assertSame(
            [BackupEventSeverity::Warning, BackupEventSeverity::Warning, BackupEventSeverity::Critical],
            array_map(static fn (BackupEvent $e): BackupEventSeverity => $e->severity, $this->events->events),
        );
        self::assertStringContainsString('90% of archive-push-queue-max (90 MiB of 100 MiB)', $this->events->last()?->message ?? '');
        self::assertStringContainsString('Archiving is failing', $this->events->last()?->message ?? '');
    }

    public function testALevelIsAnnouncedAgainAfterTheQueueFellBelowIt(): void
    {
        $watch = $this->watch();

        $this->waiting(26, failing: true);
        $watch->observe($this->now());
        $this->waiting(5);
        $watch->observe($this->now());
        $this->waiting(26, failing: true);
        $watch->observe($this->now());

        self::assertCount(2, $this->events->events);
    }

    public function testAQueueThatDrainsIntoTheRepositoryIsNotADrop(): void
    {
        $watch = $this->watch();

        $this->waiting(46, failing: true);
        $watch->observe($this->now());
        // Archiving recovered: the server's last archived is what the repository holds.
        $this->waiting(0);
        $reading = $watch->observe($this->now());

        self::assertNotContains(BackupEvent::TYPE_ARCHIVE_GAP, $this->events->types());
        self::assertTrue($reading->archivingHealthy);
        self::assertNull($watch->owedState(PgBackRestRepositoryRole::Primary)->lastFiredAt);
    }

    /**
     * pgBackRest drops the queue by reporting its segments archived: the server's last archived jumps far
     * past where the repository's archive ends.
     */
    public function testADroppedQueuePagesAndOwesAFullForEveryRepository(): void
    {
        $watch = $this->watch();

        $this->waiting(47, failing: true);
        $watch->observe($this->now());
        $this->status = new ArchiverStatus('0000000100000015000003FA', new DateTimeImmutable('2026-12-17 10:00:00'), null, null, '0000000100000015000003FB');
        $reading = $watch->observe($this->now());

        self::assertSame(BackupEvent::TYPE_ARCHIVE_GAP, $this->events->last()?->type);
        self::assertSame(BackupEventSeverity::Critical, $this->events->last()?->severity);
        self::assertContains('WAL was dropped; full backups owed', $reading->notes);
        foreach (PgBackRestRepositoryRole::cases() as $role) {
            self::assertEquals($this->now(), $watch->owedState($role)->lastFiredAt);
        }
    }

    public function testOwedFullsSurviveARestartOfTheWatch(): void
    {
        $watch = $this->watch();
        $this->waiting(47, failing: true);
        $watch->observe($this->now());
        $this->status = new ArchiverStatus('0000000100000015000003FA', new DateTimeImmutable('2026-12-17 10:00:00'), null, null, '0000000100000015000003FB');
        $watch->observe($this->now());

        $afterRestart = $this->watch();

        self::assertNotNull($afterRestart->owedState(PgBackRestRepositoryRole::Primary)->lastFiredAt);
        $afterRestart->settle(PgBackRestRepositoryRole::Primary);
        self::assertNull($afterRestart->owedState(PgBackRestRepositoryRole::Primary)->lastFiredAt);
        self::assertNotNull($afterRestart->owedState(PgBackRestRepositoryRole::Offsite)->lastFiredAt);
    }

    public function testAnUnreadableArchiverIsReportedAndNeverCountsAsHealthy(): void
    {
        $watch = new ArchiveQueueWatch(
            new class implements ArchiverStatusReaderInterface {
                public function read(): ArchiverStatus { throw new \RuntimeException('connection refused'); }
            },
            $this->segments(),
            self::QUEUE_MAX,
            $this->inspector(),
            $this->state,
            'production',
            $this->events,
        );

        $reading = $watch->observe($this->now());

        self::assertFalse($reading->archivingHealthy);
        self::assertSame(['cannot read the archiver: connection refused'], $reading->notes);
        self::assertSame([], $this->events->events);
    }

    public function testArchivingThatStillFailsIsNotHealthyEvenWithAShortQueue(): void
    {
        $this->waiting(2, failing: true);

        self::assertFalse($this->watch()->observe($this->now())->archivingHealthy);
    }

    /** $segments finished segments wait between the repository's archive end and the one being written. */
    private function waiting(int $segments, bool $failing = false): void
    {
        $archivedAt = new DateTimeImmutable('2026-12-17 00:09:53');
        $current = sprintf('00000001000000150000%04X', hexdec('3CB') + $segments + 1);

        $this->status = new ArchiverStatus(
            self::REPO_ARCHIVE_MAX,
            $archivedAt,
            $failing ? sprintf('00000001000000150000%04X', hexdec('3CC')) : null,
            $failing ? new DateTimeImmutable('2026-12-17 05:12:16') : null,
            $current,
        );
    }

    private function watch(): ArchiveQueueWatch
    {
        return new ArchiveQueueWatch(
            $this->reader(),
            $this->segments(),
            self::QUEUE_MAX,
            $this->inspector(),
            $this->state,
            'production',
            $this->events,
        );
    }

    private function inspector(): PgBackRestRepositoryInspector
    {
        return new PgBackRestRepositoryInspector(
            new PgBackRestClient($this->executor, new PgBackRestRepository('sqoura', 'write_db', '/opt/vortos/pgbackrest.env')),
            new BackupScheduleRegistry([
                new BackupSchedule('pgbackrest-full', DatabaseEngine::Postgres, BackupKind::PhysicalBase, 'production', '0 2 * * 0', BackupScheduleType::PgBackRestFull),
            ]),
            $this->reader(),
            $this->segments(),
            new FixedClock($this->now()),
        );
    }

    /** Reads whatever $this->status holds at the time of the call. */
    private function reader(): ArchiverStatusReaderInterface
    {
        return new class (fn (): ArchiverStatus => $this->status) implements ArchiverStatusReaderInterface {
            /** @param \Closure(): ArchiverStatus $current */
            public function __construct(private \Closure $current) {}
            public function read(): ArchiverStatus { return ($this->current)(); }
        };
    }

    private function segments(): WalFileSizeResolverInterface
    {
        return new class implements WalFileSizeResolverInterface {
            public function segmentBytes(): int { return 2 << 20; }
        };
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-17 10:00:00');
    }
}
