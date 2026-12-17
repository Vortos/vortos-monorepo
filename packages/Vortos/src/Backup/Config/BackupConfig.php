<?php

declare(strict_types=1);

namespace Vortos\Backup\Config;

use Closure;
use InvalidArgumentException;
use Vortos\Backup\DR\RecoveryObjectives;
use Vortos\Backup\DR\RecoveryObjectivesNotDeclaredException;
use Vortos\Backup\Domain\CompressionCodec;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Domain\RetentionPolicy;
use Vortos\Backup\Environment\DefaultEnvironment;
use Vortos\Backup\Pitr\WalCompression;
use Vortos\Backup\PgBackRest\PgBackRestOffsite;
use Vortos\Backup\PgBackRest\PgBackRestRepository;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleType;

/**
 * R8-6 (A6–A9): the single fluent surface an app uses to declare its whole backup lifecycle as
 * configuration — engine, store, cadences (backup/retention/drill), retention policy, and alerting —
 * mirroring `config/scheduler.php` → VortosSchedulerConfig. The framework owns the runtime (the
 * dedicated backup worker); the app owns only this file:
 *
 *   return BackupConfig::create()
 *       ->engine('postgres')
 *       ->store('object-store')->keyPrefix('backups')
 *       ->schedule(fn ($s) => $s
 *           ->backup('0 *​/6 * * *', kind: 'logical_full')
 *           ->retention('0 3 * * *')
 *           ->drill('0 4 * * 0'))
 *       ->retention(fn ($r) => $r->hourly(8)->daily(7)->weekly(4)->monthly(6)->maxAgeDays(90))
 *       ->alerts(fn ($a) => $a->onFailure()->channel('slack'));
 */
final class BackupConfig
{
    private ?DatabaseEngine $engine = null;
    private string $storeKey = 'object-store';
    private ?string $walStoreKey = null;
    private CompressionCodec $walCodec = CompressionCodec::None;
    private int $walCompressionLevel = WalCompression::DEFAULT_LEVEL;
    private string $keyPrefix = 'backups';
    private string $environment = DefaultEnvironment::NAME;
    private ?RecoveryObjectives $objectives = null;
    private ?string $postgresConfigFile = null;
    private ?PgBackRestRepository $pgBackRest = null;
    private ScheduleSetBuilder $schedules;
    private RetentionBuilder $retention;
    private AlertsBuilder $alerts;

    public function __construct()
    {
        $this->schedules = new ScheduleSetBuilder();
        $this->retention = new RetentionBuilder();
        $this->alerts = new AlertsBuilder();
    }

    public static function create(): self
    {
        return new self();
    }

    public function engine(string|DatabaseEngine $engine): self
    {
        $resolved = $engine instanceof DatabaseEngine ? $engine : DatabaseEngine::tryFrom($engine);
        if ($resolved === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown backup engine "%s". Known: %s.',
                (string) $engine,
                implode(', ', DatabaseEngine::all()),
            ));
        }
        $this->engine = $resolved;

        return $this;
    }

    public function store(string $storeKey): self
    {
        if ($storeKey === '') {
            throw new InvalidArgumentException('Backup store key must not be empty.');
        }
        $this->storeKey = $storeKey;

        return $this;
    }

    public function keyPrefix(string $keyPrefix): self
    {
        $this->keyPrefix = $keyPrefix;

        return $this;
    }

    /**
     * Route WAL segments to a different store from restore points.
     *
     * Restore points and WAL want opposite things from a bucket. A base backup or a logical dump is
     * exactly what you want immutable when someone is trying to destroy your data, so an Object Lock
     * (WORM) bucket suits them. WAL is the reverse: a segment lands every few minutes and retention's
     * entire job is to prune the ones older than the oldest retained base, which an immutable bucket
     * forbids by design. Object Lock is bucket-level with no per-prefix exemption, so satisfying both
     * needs two buckets.
     *
     * Left unset, WAL lives with everything else and nothing changes.
     */
    public function walStore(string $storeKey): self
    {
        if ($storeKey === '') {
            throw new InvalidArgumentException('Backup WAL store key must not be empty.');
        }
        $this->walStoreKey = $storeKey;

        return $this;
    }

    /**
     * Compress WAL segments before they are shipped (and before they are encrypted).
     *
     * A WAL segment is a fixed 16 MiB file however much log it carries, and `archive_timeout` ships
     * it on a clock rather than when it fills. On a server with steady low-volume writes almost all
     * of what reaches the object store is therefore zero padding: one measured production system
     * generated 262 MB/day of actual WAL records and shipped 22.7 GB/day of segments.
     *
     * This changes only the bytes at rest. The archiving cadence is untouched, so the RPO bought by
     * `archive_timeout` is exactly what it was.
     *
     * Only `none` and `gzip` are honoured — Zstd is named by {@see CompressionCodec} but PHP reaches
     * it only via a non-core extension, so it is rejected loudly rather than silently degraded.
     *
     * @param int $level zlib level 1-9; 1 already removes essentially all padding, higher levels buy
     *                   little on WAL because the win is runs of zeros, not entropy coding
     */
    public function walCompression(string|CompressionCodec $codec, int $level = WalCompression::DEFAULT_LEVEL): self
    {
        $resolved = $codec instanceof CompressionCodec
            ? $codec
            : (CompressionCodec::tryFrom($codec) ?? throw new InvalidArgumentException(
                sprintf("Unknown compression codec '%s'. Expected one of: none, gzip, zstd.", $codec),
            ));

        WalCompression::assertSupported($resolved);

        if ($level < 1 || $level > 9) {
            throw new InvalidArgumentException("WAL compression level must be 1-9, got {$level}.");
        }

        $this->walCodec            = $resolved;
        $this->walCompressionLevel = $level;

        return $this;
    }

    public function walCodecValue(): CompressionCodec
    {
        return $this->walCodec;
    }

    public function walCompressionLevelValue(): int
    {
        return $this->walCompressionLevel;
    }

    public function environment(string $environment): self
    {
        if ($environment === '') {
            throw new InvalidArgumentException('Backup environment must not be empty.');
        }
        $this->environment = $environment;

        return $this;
    }

    /**
     * The recovery objectives this lifecycle is held to — REQUIRED whenever any schedule is declared.
     *
     * RPO: the most recent data a recovery may lose, in seconds. Measured continuously as the age of
     * the oldest WAL the cluster has written but not yet archived.
     *
     * RTO: how long a recovery may take, in seconds. Every restore drill is judged against it, and the
     * point-in-time recovery time is projected continuously from the last drill's measured replay cost
     * and the WAL archived since the newest base backup — up to the moment the next base is due. That
     * projection is what catches a base cadence too slow for the write rate days before a drill
     * would, because replay time grows with every segment until the next base resets it.
     *
     * Declared here rather than read from the environment: the objective is a property of the
     * system's promise, not of a host, and the previous env vars fell back to built-in numbers when
     * unset.
     */
    public function objectives(int $rpoSeconds, int $rtoSeconds): self
    {
        $this->objectives = new RecoveryObjectives($rpoSeconds, $rtoSeconds);

        return $this;
    }

    public function objectivesValue(): ?RecoveryObjectives
    {
        return $this->objectives;
    }

    /**
     * The absolute path of the PostgreSQL configuration file baked into the database image (RC-5).
     *
     * Declaring it arms the `postgres-config-drift` probe: every setting the running cluster has that is not
     * a built-in default must come from this file, ALTER SYSTEM must be off, and the file must apply cleanly.
     * A hand-applied change then pages instead of living silently in the data volume.
     */
    public function postgresConfigFile(string $path): self
    {
        if (!str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1 || preg_match('#[\s\'"$`;&|<>]#', $path) === 1) {
            throw new \InvalidArgumentException(sprintf('The PostgreSQL configuration file must be a normalised absolute path, got "%s".', $path));
        }

        $this->postgresConfigFile = $path;

        return $this;
    }

    public function postgresConfigFileValue(): ?string
    {
        return $this->postgresConfigFile;
    }

    /**
     * Physical backups and the WAL archive by pgBackRest, running beside the cluster in the database
     * service's container. The repository (bucket, cipher, retention) is pgBackRest's own configuration,
     * baked into the database image; this declares only how to reach it. Its schedules are the
     * pgBackRest* entries of ->schedule(); declaring either without the other is refused at load.
     *
     * `offsite` declares the immutable second copy ({@see PgBackRestOffsite}); it needs its own full and
     * drill schedules (->pgBackRestFull(..., offsite: true)), because pgBackRest backs up one repository
     * per run and a copy that is never restored is not known to restore.
     *
     * `drillServerSettings` are `-c name=value` settings the restore drill's disposable server starts with,
     * for what only production can have (TLS whose key lives in production's tmpfs, an hba that includes
     * it). See PgBackRestRepository::$drillServerSettings.
     *
     * `archivePushQueueMaxBytes` repeats pgBackRest's archive-push-queue-max (in bytes) so the worker warns
     * as unarchived WAL fills it and takes a full backup once archiving recovers from a drop.
     *
     * @param array<string, string> $drillServerSettings
     */
    public function pgBackRest(
        string $stanza,
        string $databaseService,
        string $repositoryEnvFile,
        int $commandTimeoutSeconds = 21_600,
        ?PgBackRestOffsite $offsite = null,
        array $drillServerSettings = [],
        ?int $archivePushQueueMaxBytes = null,
    ): self {
        $this->pgBackRest = new PgBackRestRepository($stanza, $databaseService, $repositoryEnvFile, $commandTimeoutSeconds, $offsite, $drillServerSettings, $archivePushQueueMaxBytes);

        return $this;
    }

    public function pgBackRestValue(): ?PgBackRestRepository
    {
        return $this->pgBackRest;
    }

    /** @param Closure(ScheduleSetBuilder): mixed $configure */
    public function schedule(Closure $configure): self
    {
        $configure($this->schedules);

        return $this;
    }

    /** @param Closure(RetentionBuilder): mixed $configure */
    public function retention(Closure $configure): self
    {
        $configure($this->retention);

        return $this;
    }

    /** @param Closure(AlertsBuilder): mixed $configure */
    public function alerts(Closure $configure): self
    {
        $configure($this->alerts);

        return $this;
    }

    public function engineOrNull(): ?DatabaseEngine
    {
        return $this->engine;
    }

    public function resolvedEngine(): DatabaseEngine
    {
        if ($this->engine === null) {
            throw new InvalidArgumentException('config/backup.php must declare an engine via ->engine(...).');
        }

        return $this->engine;
    }

    public function storeKeyValue(): string
    {
        return $this->storeKey;
    }

    public function keyPrefixValue(): string
    {
        return $this->keyPrefix;
    }

    /** The store WAL segments belong in, or null when they share the primary store. */
    public function walStoreKeyValue(): ?string
    {
        return $this->walStoreKey;
    }

    public function environmentValue(): string
    {
        return $this->environment;
    }

    public function alertsConfig(): AlertsBuilder
    {
        return $this->alerts;
    }

    /**
     * The concrete, engine/environment-bound schedules (backup + retention + drill).
     *
     * @return list<BackupSchedule>
     */
    public function buildSchedules(): array
    {
        $engine = $this->resolvedEngine();
        $schedules = [];

        // A lifecycle with no objective has nothing to be measured against: its drills cannot miss and
        // its recovery-time projection has no line to cross. Refused at load, so the gap fails the boot
        // (and every deploy gate that compiles the container) instead of reappearing as a silent default.
        if ($this->schedules->entries() !== [] && $this->objectives === null) {
            throw RecoveryObjectivesNotDeclaredException::create();
        }

        $pgBackRestTypes = array_values(array_filter(
            array_map(static fn (array $entry): BackupScheduleType => $entry['type'], $this->schedules->entries()),
            static fn (BackupScheduleType $type): bool => $type->isPgBackRest(),
        ));
        if ($this->pgBackRest === null && $pgBackRestTypes !== []) {
            throw new InvalidArgumentException('config/backup.php schedules pgBackRest but does not declare its repository: add ->pgBackRest(...).');
        }
        if ($this->pgBackRest !== null && !\in_array(BackupScheduleType::PgBackRestFull, $pgBackRestTypes, true)) {
            // Differentials refer to a full, and expiry keys off fulls: without a full schedule the
            // repository holds one full for ever and every restore point depends on it.
            throw new InvalidArgumentException('config/backup.php declares ->pgBackRest(...) without a ->pgBackRestFull(...) schedule.');
        }
        $offsiteTypes = array_values(array_map(
            static fn (array $entry): BackupScheduleType => $entry['type'],
            array_filter($this->schedules->entries(), static fn (array $entry): bool => $entry['repository'] === PgBackRestRepositoryRole::Offsite),
        ));
        if ($offsiteTypes !== [] && $this->pgBackRest?->offsite === null) {
            throw new InvalidArgumentException('config/backup.php schedules the off-site pgBackRest repository but does not declare it: add ->pgBackRest(offsite: new PgBackRestOffsite(...)).');
        }
        if ($this->pgBackRest?->offsite !== null) {
            // A copy with no full of its own holds nothing to restore, and one never drilled is a promise.
            foreach (['pgBackRestFull' => BackupScheduleType::PgBackRestFull, 'pgBackRestDrill' => BackupScheduleType::PgBackRestDrill] as $method => $required) {
                if (!\in_array($required, $offsiteTypes, true)) {
                    throw new InvalidArgumentException(sprintf('config/backup.php declares an off-site pgBackRest repository without a ->%s(..., offsite: true) schedule.', $method));
                }
            }
        }

        foreach ($this->schedules->entries() as $entry) {
            $schedules[] = new BackupSchedule(
                name: $entry['name'],
                engine: $engine,
                kind: $entry['kind'],
                environment: $this->environment,
                cron: $entry['cron'],
                type: $entry['type'],
                repository: $entry['repository'],
                verifyScope: $entry['verifyScope'],
            );
        }

        return $schedules;
    }

    /**
     * The effective retention policy — using the app's explicit hourly, or (when unset and a sub-daily
     * backup cadence is declared) a value derived from that cadence so sub-daily restore points survive.
     */
    public function buildRetentionPolicy(RetentionDerivation $derivation = new RetentionDerivation()): RetentionPolicy
    {
        $derivedHourly = 0;

        if (!$this->retention->hourlyWasSetExplicitly()) {
            $backupCron = $this->schedules->firstBackupCron();
            if ($backupCron !== null) {
                $derivedHourly = $derivation->hourlyFor($backupCron);
            }
        }

        return $this->retention->build($derivedHourly);
    }
}
