<?php

declare(strict_types=1);

namespace Vortos\Backup\Event;

use DateTimeImmutable;
use Vortos\Backup\Domain\BackupArtifact;
use Vortos\Backup\Domain\DatabaseEngine;

/**
 * A backup lifecycle event broadcast on the {@see BackupEventSinkInterface} seam.
 *
 * This is the decoupling point from Block 17 (`vortos-alerts`): Block 19 emits typed
 * events (a failed backup is `Critical`); the in-core logging sink records them now,
 * and a Block-17 alerting sink later turns `Critical` into a page — with zero changes
 * here.
 */
final readonly class BackupEvent
{
    public const TYPE_SUCCEEDED = 'backup.succeeded';
    public const TYPE_FAILED = 'backup.failed';
    public const TYPE_INTEGRITY_FAILED = 'backup.integrity_failed';
    public const TYPE_RETENTION_APPLIED = 'backup.retention_applied';
    public const TYPE_DRILL_SUCCEEDED = 'backup.drill_succeeded';
    public const TYPE_DRILL_FAILED = 'backup.drill_failed';

    /**
     * The restore worked but took longer than the declared recovery time objective. Critical, not a
     * warning: the objective is a promise about an outage, and a drill is the only evidence of
     * whether it would be kept.
     */
    public const TYPE_DRILL_OVER_OBJECTIVE = 'backup.drill_over_objective';
    public const TYPE_REPLICATION_FAILED = 'backup.replication_failed';
    public const TYPE_IMMUTABILITY_VIOLATION = 'backup.immutability_violation';

    /**
     * The dead-man's counterpart to {@see TYPE_FAILED}. `backup.failed` says "a run was attempted and
     * threw"; this says "no run has succeeded in far too long", which is the only one of the two that
     * can be raised when the worker is not running at all. See {@see \Vortos\Backup\Health\BackupFreshnessInspector}.
     */
    public const TYPE_STALE = 'backup.stale';

    /**
     * WAL waiting to be archived passed 50, 75 or 90 % of pgBackRest's archive-push-queue-max (the level is
     * the event's scope). At 100 % pgBackRest drops it. See {@see \Vortos\Backup\PgBackRest\ArchiveQueueWatch}.
     */
    public const TYPE_ARCHIVE_QUEUE_FILLING = 'backup.archive_queue_filling';

    /** pgBackRest dropped WAL it could not archive: point-in-time recovery has a hole until a new full. */
    public const TYPE_ARCHIVE_GAP = 'backup.archive_gap';

    /**
     * The off-site repository's WAL trails the primary's by more than an hour (warning) or a day (critical):
     * the copier cannot reach it or is not running. The level is the scope. Past the primary's retention
     * the WAL it still needs is gone. See {@see \Vortos\Backup\PgBackRest\PgBackRestWalCopier}.
     */
    public const TYPE_OFFSITE_WAL_LAGGING = 'backup.offsite_wal_lagging';

    public function __construct(
        public string $type,
        public BackupEventSeverity $severity,
        public DatabaseEngine $engine,
        public string $environment,
        public string $message,
        public DateTimeImmutable $occurredAt,
        public ?BackupArtifact $artifact = null,
        public ?string $error = null,
        /**
         * Which restore path a drill event is about (`logical_full`, `pgbackrest`, `pgbackrest:offsite`).
         * Two paths drill the same engine daily, so without it a pass on one would close the other's
         * failure. Null for events that are not about one path.
         */
        public ?string $scope = null,
    ) {}

    public function withScope(string $scope): self
    {
        return new self($this->type, $this->severity, $this->engine, $this->environment, $this->message,
            $this->occurredAt, $this->artifact, $this->error, $scope);
    }

    public static function succeeded(BackupArtifact $artifact, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_SUCCEEDED,
            BackupEventSeverity::Info,
            $artifact->engine,
            $artifact->environment,
            sprintf('Backup %s stored (%d bytes).', $artifact->id->value(), $artifact->sizeBytes),
            $at,
            $artifact,
        );
    }

    public static function failed(DatabaseEngine $engine, string $environment, string $error, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_FAILED,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Backup failed for %s/%s.', $engine->value, $environment),
            $at,
            null,
            $error,
        );
    }

    /**
     * Raised when the newest catalogued backup is older than the cadence allows — including the
     * "never taken one" case, which is reported at the same Critical severity because an environment
     * that has never been backed up is not less urgent than one that stopped.
     */
    public static function stale(
        DatabaseEngine $engine,
        string $environment,
        string $detail,
        DateTimeImmutable $at,
    ): self {
        return new self(
            self::TYPE_STALE,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Backups are stale for %s/%s.', $engine->value, $environment),
            $at,
            null,
            $detail,
        );
    }

    public static function integrityFailed(DatabaseEngine $engine, string $environment, string $error, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_INTEGRITY_FAILED,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Backup integrity verification failed for %s/%s.', $engine->value, $environment),
            $at,
            null,
            $error,
        );
    }

    public static function retentionApplied(DatabaseEngine $engine, string $environment, int $deleted, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_RETENTION_APPLIED,
            BackupEventSeverity::Info,
            $engine,
            $environment,
            sprintf('Retention applied for %s/%s: %d artifact(s) deleted.', $engine->value, $environment, $deleted),
            $at,
        );
    }

    public static function drillSucceeded(DatabaseEngine $engine, string $environment, int $rtoMs, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_DRILL_SUCCEEDED,
            BackupEventSeverity::Info,
            $engine,
            $environment,
            sprintf('Restore drill succeeded for %s/%s (RTO: %dms).', $engine->value, $environment, $rtoMs),
            $at,
        );
    }

    public static function drillOverObjective(
        DatabaseEngine $engine,
        string $environment,
        int $rtoMs,
        int $rtoObjectiveSeconds,
        DateTimeImmutable $at,
    ): self {
        return new self(
            self::TYPE_DRILL_OVER_OBJECTIVE,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf(
                'Restore drill for %s/%s restored the data but missed the recovery time objective (RTO: %dms, objective: %ds).',
                $engine->value,
                $environment,
                $rtoMs,
                $rtoObjectiveSeconds,
            ),
            $at,
        );
    }

    public static function drillFailed(DatabaseEngine $engine, string $environment, string $error, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_DRILL_FAILED,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Restore drill FAILED for %s/%s.', $engine->value, $environment),
            $at,
            null,
            $error,
        );
    }

    public static function replicationFailed(DatabaseEngine $engine, string $environment, string $error, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_REPLICATION_FAILED,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Secondary replication failed for %s/%s.', $engine->value, $environment),
            $at,
            null,
            $error,
        );
    }

    public static function immutabilityViolation(DatabaseEngine $engine, string $environment, string $detail, DateTimeImmutable $at): self
    {
        return new self(
            self::TYPE_IMMUTABILITY_VIOLATION,
            BackupEventSeverity::Critical,
            $engine,
            $environment,
            sprintf('Immutability violation for %s/%s: %s.', $engine->value, $environment, $detail),
            $at,
            null,
            $detail,
        );
    }
}
