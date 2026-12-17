<?php

declare(strict_types=1);

namespace Vortos\Backup\Runtime;

use DateTimeImmutable;
use Vortos\Backup\Schedule\BackupSchedule;

/**
 * Executes one due backup-lifecycle occurrence (backup / retention / drill) in-process — the seam the
 * worker dispatches through. A failure throws so the worker can back off and alert.
 *
 * Returns a {@see LifecycleOutcome} rather than a summary string because "did nothing, the lock was
 * held" is a distinct result from "ran to completion", and only the latter may advance the schedule's
 * watermark. Collapsing the two cost production four days of logical backups.
 *
 * IDEMPOTENT PER OCCURRENCE. `$occurrence` is the scheduled time this run is for. A backup that already
 * landed for it — taken by an earlier attempt that then failed on a later step, or by an operator — is
 * reported as completed instead of taken again: on 2026-11-15 a full landed at 02:30:26, the read-back
 * after it failed, and the retry took a second full at 02:34:59. Null when the occurrence is unknown (a
 * cold start without a watermark), where the run simply runs.
 */
interface BackupLifecycleRunnerInterface
{
    public function execute(BackupSchedule $schedule, ?DateTimeImmutable $occurrence = null): LifecycleOutcome;
}
