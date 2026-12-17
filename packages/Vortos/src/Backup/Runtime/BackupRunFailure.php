<?php

declare(strict_types=1);

namespace Vortos\Backup\Runtime;

use DateTimeImmutable;
use Vortos\Backup\Schedule\BackupSchedule;

/**
 * One failed attempt of a scheduled backup-lifecycle run, kept in the database.
 *
 * WHY IN THE DATABASE. The worker's own output reaches the log pipeline only, and logs are kept for 14
 * days. On 2026-11-15 a full backup landed and the worker still counted the run failed and retried; by
 * the time anyone asked why, the reason was gone. One small row per failed attempt, kept for a bounded
 * window, answers "why did this run fail" for as long as the question is likely to be asked.
 */
final readonly class BackupRunFailure
{
    /** The error text kept; pgBackRest's own explanation fits, a runaway stack does not. */
    public const MAX_ERROR_BYTES = 4000;

    public string $error;

    public function __construct(
        public string $id,
        public string $schedule,
        public string $type,
        public string $repository,
        /** The scheduled occurrence the run was for; null on a cold start with no watermark. */
        public ?DateTimeImmutable $occurrence,
        public int $attempt,
        /** This attempt used up the retries: the occurrence is abandoned and the dead-man alert raised. */
        public bool $gaveUp,
        string $error,
        public DateTimeImmutable $failedAt,
    ) {
        $this->error = \strlen($error) > self::MAX_ERROR_BYTES
            ? mb_strcut($error, 0, self::MAX_ERROR_BYTES - 3, 'UTF-8') . '...'
            : $error;
    }

    public static function of(BackupSchedule $schedule, ?DateTimeImmutable $occurrence, int $attempt, bool $gaveUp, string $error, DateTimeImmutable $at): self
    {
        return new self(
            id: sprintf('%s-%s', $at->format('Ymd\THis'), bin2hex(random_bytes(6))),
            schedule: $schedule->name,
            type: $schedule->type->value,
            repository: $schedule->repository->value,
            occurrence: $occurrence,
            attempt: $attempt,
            gaveUp: $gaveUp,
            error: $error,
            failedAt: $at,
        );
    }
}
