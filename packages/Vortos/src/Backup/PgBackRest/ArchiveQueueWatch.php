<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

use DateTimeImmutable;
use Throwable;
use Vortos\Backup\DR\ArchiverStatusReaderInterface;
use Vortos\Backup\Event\BackupEvent;
use Vortos\Backup\Event\BackupEventSeverity;
use Vortos\Backup\Event\BackupEventSinkInterface;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Health\WalFileSizeResolverInterface;
use Vortos\Backup\Runtime\ScheduleState;
use Vortos\Backup\Runtime\ScheduleStateStoreInterface;

/**
 * Watches the WAL waiting to be archived against pgBackRest's archive-push-queue-max, on every worker tick.
 *
 * WHY. When archiving cannot reach a repository, WAL piles up in pg_wal. At archive-push-queue-max
 * pgBackRest drops the whole queue (it reports those segments archived so the disk does not fill and
 * the database stays up), and every backup taken before then can no longer be rolled forward past the
 * hole. The dead-man and the repository probe say so only after the fact; the queue fills over hours,
 * which is time to fix the cause. So:
 *
 *  - WARN at 50 % and 75 %, CRITICAL at 90 % — once per level on the way up, re-armed when the queue
 *    falls back below it;
 *  - a DROP is recognised when the queue that stood at 90 % or more empties while the primary repository's
 *    archive ends well behind what the server reports archived (the same test the repository probe pages
 *    on). It raises `backup.archive_gap` and marks a full backup OWED for every pgBackRest repository;
 *  - the worker takes the owed fulls as soon as archiving is healthy again ({@see isArchivingHealthy()}),
 *    because a full needs no WAL from before it: it is the only thing that restores point-in-time
 *    recovery from that moment on. The owed mark is kept in the worker's state store, so a restart
 *    between the drop and the recovery still takes the backup.
 *
 * The level is held in this process between ticks. The worker is one long-running CLI process, not a
 * request worker; after a restart the first crossing is announced again, which the alert dedupe absorbs.
 */
final class ArchiveQueueWatch
{
    /** Percent levels, in rising order, and how loudly each is announced. */
    public const LEVELS = [50 => BackupEventSeverity::Warning, 75 => BackupEventSeverity::Warning, 90 => BackupEventSeverity::Critical];
    /** The level from which an emptied queue is checked for a drop. */
    private const DROP_WATCH_PERCENT = 90;
    /** Below this the queue is draining normally and owed fulls may run. */
    private const HEALTHY_BELOW_PERCENT = 50;
    private const OWED_KEY_PREFIX = 'archive-gap-full:';

    private int $level = 0;

    public function __construct(
        private readonly ArchiverStatusReaderInterface $archiver,
        private readonly WalFileSizeResolverInterface $segmentSize,
        private readonly int $queueMaxBytes,
        private readonly PgBackRestRepositoryInspector $primary,
        private readonly ScheduleStateStoreInterface $state,
        private readonly string $environment,
        private readonly ?BackupEventSinkInterface $events = null,
    ) {}

    public function observe(DateTimeImmutable $now): ArchiveQueueReading
    {
        try {
            $status = $this->archiver->read();
            $segmentBytes = $this->segmentSize->segmentBytes();
        } catch (Throwable $e) {
            return ArchiveQueueReading::unreadable($e->getMessage());
        }

        $backlog = 0;
        if ($status->currentWal !== null && $status->lastArchivedWal !== null && ($archived = WalFileName::ofArchived($status->lastArchivedWal)) !== null) {
            // Segments finished but not archived: everything after the last archived, before the one being written.
            $backlog = max(0, WalFileName::parse($status->currentWal)->sequence($segmentBytes) - $archived->sequence($segmentBytes) - 1) * $segmentBytes;
        }
        $percent = (int) floor($backlog * 100 / $this->queueMaxBytes);
        $previous = $this->level;
        $this->level = self::levelOf($percent);

        $notes = [];
        if ($this->level > $previous) {
            $this->emit(
                BackupEvent::TYPE_ARCHIVE_QUEUE_FILLING,
                self::LEVELS[$this->level],
                sprintf(
                    'WAL waiting to be archived is %d%% of archive-push-queue-max (%s of %s); at 100%% pgBackRest drops it and point-in-time recovery gets a hole. Archiving is %s.',
                    $percent,
                    self::size($backlog),
                    self::size($this->queueMaxBytes),
                    $status->isFailing() ? 'failing (see pg_stat_archiver and the database log)' : 'slower than WAL is written',
                ),
                $now,
                'level-' . $this->level,
            );
            $notes[] = sprintf('archive queue %d%% full', $percent);
        }

        if ($previous >= self::DROP_WATCH_PERCENT && $percent < self::DROP_WATCH_PERCENT && $this->queueWasDropped()) {
            $this->emit(
                BackupEvent::TYPE_ARCHIVE_GAP,
                BackupEventSeverity::Critical,
                'pgBackRest dropped WAL it could not archive (archive-push-queue-max reached): backups taken before now cannot be recovered past the gap. A full backup of each repository will be taken once archiving works.',
                $now,
                null,
            );
            $this->owe($now);
            $notes[] = 'WAL was dropped; full backups owed';
        }

        return new ArchiveQueueReading($backlog, $percent, !$status->isFailing() && $percent < self::HEALTHY_BELOW_PERCENT, $notes);
    }

    /**
     * Whether a full is owed for this repository: lastFiredAt is when it became owed (null: none is),
     * and the failure count and retry time back off a full that keeps failing.
     */
    public function owedState(PgBackRestRepositoryRole $role): ScheduleState
    {
        return $this->state->get(self::OWED_KEY_PREFIX . $role->value);
    }

    public function putOwedState(PgBackRestRepositoryRole $role, ScheduleState $state): void
    {
        $this->state->put(self::OWED_KEY_PREFIX . $role->value, $state);
    }

    /** The owed full was taken (or one since the drop already exists). */
    public function settle(PgBackRestRepositoryRole $role): void
    {
        $this->state->put(self::OWED_KEY_PREFIX . $role->value, new ScheduleState());
    }

    private function owe(DateTimeImmutable $now): void
    {
        foreach (PgBackRestRepositoryRole::cases() as $role) {
            if ($this->owedState($role)->lastFiredAt === null) {
                $this->state->put(self::OWED_KEY_PREFIX . $role->value, new ScheduleState(lastFiredAt: $now));
            }
        }
    }

    /**
     * The queue emptied: drained into the repository, or dropped. Drained means the repository's archive
     * reaches what the server reports archived; dropped means it ends well behind.
     */
    private function queueWasDropped(): bool
    {
        try {
            $facts = $this->primary->assess()->facts;
        } catch (Throwable) {
            return false;
        }
        $lag = $facts['archive_lag_segments'] ?? null;

        return \is_int($lag) && $lag > PgBackRestRepositoryInspector::MAX_ARCHIVE_LAG_SEGMENTS;
    }

    private function emit(string $type, BackupEventSeverity $severity, string $message, DateTimeImmutable $now, ?string $scope): void
    {
        if ($this->events === null) {
            return;
        }
        $event = new BackupEvent($type, $severity, DatabaseEngine::Postgres, $this->environment, $message, $now);
        try {
            $this->events->emit($scope === null ? $event : $event->withScope($scope));
        } catch (Throwable) {
            // An alerter that breaks must not stop the worker.
        }
    }

    private static function levelOf(int $percent): int
    {
        $level = 0;
        foreach (array_keys(self::LEVELS) as $threshold) {
            if ($percent >= $threshold) {
                $level = $threshold;
            }
        }

        return $level;
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? sprintf('%.2f GiB', $bytes / 1024 ** 3) : sprintf('%d MiB', intdiv($bytes, 1024 ** 2));
    }
}
