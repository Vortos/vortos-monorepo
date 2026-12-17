<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

use DateTimeImmutable;
use Throwable;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Event\BackupEvent;
use Vortos\Backup\Event\BackupEventSeverity;
use Vortos\Backup\Event\BackupEventSinkInterface;

/**
 * Copies archived WAL from the primary repository into the off-site one ({@see PgBackRestOffsite::$walCopyConfig}).
 *
 * WHY A COPY. The server archives to the primary alone, so an outage at the off-site provider can never hold
 * up the primary's archive or make pgBackRest drop WAL. This catches the off-site copy up afterwards, in
 * order, from what the primary already holds.
 *
 * HOW. The off-site repository's newest segment is read once (and again after any failure: never assumed),
 * then every tick lists only the primary's newest archive directories (a directory holds 4 GiB of WAL), and
 * copies each newer segment, oldest first, plus any timeline history the off-site copy lacks. A failure stops
 * the tick at that segment, so nothing is ever skipped; the next tick retries it. pgBackRest accepts a segment
 * it already holds with the same checksum, so a retry after a half-done copy is harmless.
 *
 * Listing reads few objects: one directory of the primary per tick, and the off-site repository only on a
 * re-sync. Each copy is one fetch from the primary and one upload, never a read of the off-site copy.
 *
 * LAG. Measured as the age of the oldest segment not yet copied, from the copier's clock. Over an hour a
 * warning, over a day critical (once per level, re-armed on catching up): the primary expires WAL with its
 * retention, and once the off-site copy needs a segment the primary no longer holds, its point-in-time chain
 * has a hole only a new off-site full repairs. The off-site repository probe pages on the same condition.
 *
 * Runs as its own long-lived process (`vortos:backup:pgbackrest-wal-copy`), never inside the backup worker: an
 * off-site backup waits for its last segment to arrive, and the worker is busy running it.
 */
final class PgBackRestWalCopier
{
    /** At most this many files per tick, so a long catch-up still yields to signals and fresh lag readings. */
    public const BATCH = 200;
    /** Lag levels in seconds, rising, and how loudly each is announced. */
    public const LAG_LEVELS = [3600 => BackupEventSeverity::Warning, 86_400 => BackupEventSeverity::Critical];

    private const SEGMENT = '/^([0-9A-F]{24})-[0-9a-f]{40}(\.[a-z0-9]+)?$/';
    private const HISTORY = '/^[0-9A-F]{8}\.history$/';
    private const ARCHIVE_ID = '/^(\d+)-(\d+)$/';
    private const DIRECTORY = '/^[0-9A-F]{16}$/';

    /** @var array<string, string|null> archive id => newest segment the off-site copy holds (null: none) */
    private ?array $offsiteNewest = null;
    /** @var array<string, true> "<archive id>/<history file>" the off-site copy holds */
    private array $offsiteHistory = [];
    /** When the oldest segment still to copy was first seen pending (null: caught up). */
    private ?DateTimeImmutable $behindSince = null;
    private int $level = 0;

    public function __construct(
        private readonly PgBackRestClient $client,
        private readonly string $environment,
        private readonly ?BackupEventSinkInterface $events = null,
    ) {
        if ($client->repository()->offsite?->isWalCopied() !== true) {
            throw new \LogicException('The WAL copier needs an off-site repository fed by copy (PgBackRestOffsite walCopyConfig).');
        }
    }

    public function tick(DateTimeImmutable $now): PgBackRestWalCopyResult
    {
        try {
            $this->offsiteNewest ??= $this->readOffsite();
            $archiveId = $this->newestArchiveId(PgBackRestRepositoryRole::Primary);
            if ($archiveId === null) {
                return new PgBackRestWalCopyResult(0, 0, null);
            }
            $pending = $this->pending($archiveId);
        } catch (Throwable $e) {
            $this->offsiteNewest = null;

            return $this->failed(0, $e, $now);
        }

        $copied = 0;
        foreach (\array_slice($pending, 0, self::BATCH) as $file) {
            try {
                $this->client->copyArchivedToOffsite($file);
            } catch (Throwable $e) {
                // Re-read the off-site copy next time rather than trust this process's idea of it.
                $this->offsiteNewest = null;

                return $this->failed($copied, $e, $now, \count($pending) - $copied);
            }
            ++$copied;
            if (preg_match(self::HISTORY, $file) === 1) {
                $this->offsiteHistory[$archiveId . '/' . $file] = true;
            } else {
                $this->offsiteNewest[$archiveId] = $file;
            }
        }

        $left = \count($pending) - $copied;
        $this->observeLag($left, $now);

        return new PgBackRestWalCopyResult($copied, $left, null);
    }

    /**
     * Files the primary holds that the off-site copy lacks, in copy order: histories first (a segment on a new
     * timeline is useless without its history), then segments oldest first.
     *
     * @return list<string>
     */
    private function pending(string $archiveId): array
    {
        $base = $this->archivePath() . '/' . $archiveId;
        $entries = $this->client->list(PgBackRestRepositoryRole::Primary, $base);
        $newest = $this->offsiteNewest[$archiveId] ?? null;

        $histories = [];
        $directories = [];
        foreach ($entries as $name => $type) {
            if ($type === 'file' && preg_match(self::HISTORY, $name) === 1 && !isset($this->offsiteHistory[$archiveId . '/' . $name])) {
                $histories[] = $name;
            } elseif ($type === 'path' && preg_match(self::DIRECTORY, $name) === 1 && ($newest === null || strcmp($name, substr($newest, 0, 16)) >= 0)) {
                $directories[] = $name;
            }
        }
        sort($histories, \SORT_STRING);
        sort($directories, \SORT_STRING);

        $segments = [];
        foreach ($directories as $directory) {
            foreach ($this->client->list(PgBackRestRepositoryRole::Primary, $base . '/' . $directory) as $name => $type) {
                // Partial segments (a promotion's last, incomplete one) and backup labels are not copied:
                // the off-site copy's own backups write their labels, and a partial is never replayed.
                if ($type === 'file' && preg_match(self::SEGMENT, $name, $m) === 1 && !str_contains($name, '.partial') && ($newest === null || strcmp($m[1], $newest) > 0)) {
                    $segments[] = $m[1];
                }
            }
        }
        // String order throughout: WAL names are all digits often enough that PHP would compare them as
        // floats, which cannot tell two adjacent 24-digit names apart.
        $segments = array_values(array_unique($segments, \SORT_STRING));
        sort($segments, \SORT_STRING);

        return [...$histories, ...$segments];
    }

    /** @return array<string, string|null> */
    private function readOffsite(): array
    {
        $this->offsiteHistory = [];
        $newest = [];
        $base = $this->archivePath();
        foreach ($this->client->list(PgBackRestRepositoryRole::Offsite, $base) as $archiveId => $type) {
            if ($type !== 'path' || preg_match(self::ARCHIVE_ID, $archiveId) !== 1) {
                continue;
            }
            $directories = [];
            foreach ($this->client->list(PgBackRestRepositoryRole::Offsite, $base . '/' . $archiveId) as $name => $entryType) {
                if ($entryType === 'file' && preg_match(self::HISTORY, $name) === 1) {
                    $this->offsiteHistory[$archiveId . '/' . $name] = true;
                } elseif ($entryType === 'path' && preg_match(self::DIRECTORY, $name) === 1) {
                    $directories[] = $name;
                }
            }
            rsort($directories, \SORT_STRING);
            $newest[$archiveId] = null;
            // The newest directory can be empty (expiry, or a copy that died before its first segment).
            foreach ($directories as $directory) {
                $segments = [];
                foreach ($this->client->list(PgBackRestRepositoryRole::Offsite, $base . '/' . $archiveId . '/' . $directory) as $name => $entryType) {
                    if ($entryType === 'file' && preg_match(self::SEGMENT, $name, $m) === 1 && !str_contains($name, '.partial')) {
                        $segments[] = $m[1];
                    }
                }
                if ($segments !== []) {
                    sort($segments, \SORT_STRING);
                    $newest[$archiveId] = $segments[\count($segments) - 1];
                    break;
                }
            }
        }

        return $newest;
    }

    private function newestArchiveId(PgBackRestRepositoryRole $role): ?string
    {
        $best = null;
        $bestOrder = -1;
        foreach ($this->client->list($role, $this->archivePath()) as $name => $type) {
            // `<server version>-<n>`: n rises with every stanza-upgrade, and only the newest receives WAL.
            if ($type === 'path' && preg_match(self::ARCHIVE_ID, $name, $m) === 1 && (int) $m[2] > $bestOrder) {
                $best = $name;
                $bestOrder = (int) $m[2];
            }
        }

        return $best;
    }

    private function archivePath(): string
    {
        return 'archive/' . $this->client->repository()->stanza;
    }

    private function failed(int $copied, Throwable $e, DateTimeImmutable $now, ?int $left = null): PgBackRestWalCopyResult
    {
        // Still behind: the lag keeps growing while the off-site copy cannot be reached.
        $this->observeLag(max(1, $left ?? 1), $now);

        return new PgBackRestWalCopyResult($copied, $left, $e->getMessage());
    }

    private function observeLag(int $left, DateTimeImmutable $now): void
    {
        if ($left === 0) {
            $this->behindSince = null;
            $this->level = 0;

            return;
        }
        $this->behindSince ??= $now;
        $age = $now->getTimestamp() - $this->behindSince->getTimestamp();

        $level = 0;
        foreach (array_keys(self::LAG_LEVELS) as $threshold) {
            if ($age >= $threshold) {
                $level = $threshold;
            }
        }
        if ($level > $this->level) {
            $this->emit($level, $age, $now);
        }
        $this->level = $level;
    }

    private function emit(int $level, int $age, DateTimeImmutable $now): void
    {
        if ($this->events === null) {
            return;
        }
        $event = new BackupEvent(
            BackupEvent::TYPE_OFFSITE_WAL_LAGGING,
            self::LAG_LEVELS[$level],
            DatabaseEngine::Postgres,
            $this->environment,
            sprintf(
                'The off-site repository has not received WAL for %s: the copier cannot reach it or keeps failing. '
                . 'The primary is unaffected. Once the primary expires WAL the off-site copy still lacks, the off-site '
                . 'point-in-time chain has a hole until its next full backup.',
                $age >= 86_400 ? sprintf('%.1f days', $age / 86_400) : sprintf('%d minutes', intdiv($age, 60)),
            ),
            $now,
        );
        try {
            $this->events->emit($event->withScope('level-' . $level));
        } catch (Throwable) {
            // An alerter that breaks must not stop the copy.
        }
    }
}
