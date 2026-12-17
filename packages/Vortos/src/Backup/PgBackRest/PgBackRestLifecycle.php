<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

use DateTimeImmutable;
use RuntimeException;
use Vortos\Backup\Runtime\LifecycleOutcome;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleType;

/**
 * What the backup worker does when a pgBackRest schedule is due. Failures throw, so the worker's
 * bounded retry and its dead-man `backup.failed` alert cover pgBackRest exactly as they cover the rest.
 */
final class PgBackRestLifecycle
{
    public function __construct(
        private readonly PgBackRestClient $client,
        private readonly PgBackRestDrill $drill,
    ) {}

    public function execute(BackupSchedule $schedule, ?DateTimeImmutable $occurrence = null): LifecycleOutcome
    {
        return match ($schedule->type) {
            BackupScheduleType::PgBackRestFull => $this->backup(PgBackRestBackupType::Full, $schedule->repository, $occurrence),
            BackupScheduleType::PgBackRestDifferential => $this->backup(PgBackRestBackupType::Differential, $schedule->repository, $occurrence),
            BackupScheduleType::PgBackRestVerify => $this->verify($schedule->repository, $schedule->verifyScope),
            BackupScheduleType::PgBackRestDrill => $this->drill($schedule->environment, $schedule->repository),
            default => throw new RuntimeException(sprintf('Schedule "%s" is not a pgBackRest schedule.', $schedule->name)),
        };
    }

    private function backup(PgBackRestBackupType $type, PgBackRestRepositoryRole $role, ?DateTimeImmutable $occurrence): LifecycleOutcome
    {
        // Before taking one, ask the repository whether this occurrence's backup is already there. A
        // retry after a failure that came AFTER the backup (the read-back below, a timeout while
        // pgBackRest was finishing) would otherwise take the same backup twice.
        if ($occurrence !== null) {
            $landed = $this->landedSince($type, $role, $occurrence);
            if ($landed !== null) {
                return LifecycleOutcome::completed(sprintf(
                    'pgBackRest %s%s %s already stored for the %s occurrence; not taken again',
                    $role === PgBackRestRepositoryRole::Offsite ? 'off-site ' : '',
                    $landed->type->value,
                    $landed->label,
                    $occurrence->format('Y-m-d H:i'),
                ));
            }
        }

        $this->client->backup($type, $role);
        $newest = $this->client->info($role)->newest();

        // pgBackRest promotes a differential to a full when no full exists yet — still the backup asked for.
        // Anything else means the repository does not list what was just taken.
        if ($newest === null || ($newest->type !== $type && $newest->type !== PgBackRestBackupType::Full)) {
            throw new RuntimeException(sprintf('pgbackrest backup --type=%s exited 0 but the %s repository lists no such backup.', $type->value, $role->value));
        }

        return LifecycleOutcome::completed(sprintf(
            'pgBackRest %s%s %s stored (%s of data, %s added to the repository)',
            $role === PgBackRestRepositoryRole::Offsite ? 'off-site ' : '',
            $newest->type->value,
            $newest->label,
            self::bytes($newest->databaseBytes),
            self::bytes($newest->repositoryDeltaBytes),
        ));
    }

    /**
     * A backup of at least the asked-for type that started at or after the occurrence: a full answers
     * for a differential (it holds everything a differential would), never the other way round. A set
     * pgBackRest marked with a checksum error does not count.
     */
    private function landedSince(PgBackRestBackupType $type, PgBackRestRepositoryRole $role, DateTimeImmutable $occurrence): ?PgBackRestBackupSet
    {
        $accepted = $type === PgBackRestBackupType::Full
            ? [PgBackRestBackupType::Full]
            : [PgBackRestBackupType::Full, PgBackRestBackupType::Differential];
        $newest = $this->client->info($role)->newest(...$accepted);

        return $newest !== null && $newest->startedAt >= $occurrence ? $newest : null;
    }

    private function verify(PgBackRestRepositoryRole $role, PgBackRestVerifyScope $scope): LifecycleOutcome
    {
        $set = null;
        if ($scope === PgBackRestVerifyScope::NewestBackup) {
            $set = $this->client->info($role)->newest()->label
                ?? throw new RuntimeException(sprintf('the %s repository lists no backup to verify.', $role->value));
        }

        $report = $this->client->verify($role, $set);

        return LifecycleOutcome::completed(sprintf(
            'pgBackRest %s repository %s verified against its checksums (%d backup files, %d WAL files)',
            $role->value,
            $set !== null ? 'backup ' . $set : 'in full',
            $report->filesChecked(),
            $report->walChecked(),
        ));
    }

    private function drill(string $environment, PgBackRestRepositoryRole $role): LifecycleOutcome
    {
        $report = $this->drill->run($environment, $role);

        if (!$report->restored()) {
            throw new RuntimeException(sprintf(
                'pgBackRest restore drill did not pass (outcome=%s%s)',
                $report->outcome->value,
                $report->error !== null ? ': ' . $report->error : '',
            ));
        }

        // Over objective is completed, not thrown: the restore worked, and the drill has already emitted
        // the Critical drill_over_objective event (same reasoning as BackupLifecycleRunner::runDrill()).
        return LifecycleOutcome::completed(sprintf('pgBackRest drill %s (%s, rto=%dms)', $report->outcome->value, $report->artifactId, $report->rtoMs));
    }

    private static function bytes(int $bytes): string
    {
        return $bytes >= 1 << 30
            ? sprintf('%.2f GiB', $bytes / (1 << 30))
            : sprintf('%.1f MiB', $bytes / (1 << 20));
    }
}
