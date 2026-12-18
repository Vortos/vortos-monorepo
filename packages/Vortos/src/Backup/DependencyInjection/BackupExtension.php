<?php

declare(strict_types=1);

namespace Vortos\Backup\DependencyInjection;

use Psr\Clock\ClockInterface;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Observability\BackupFreshnessCollector;
use Vortos\Backup\Observability\BackupFreshnessCollectorFactory;
use Vortos\Backup\Observability\DrillOutcomeCollector;
use Vortos\Backup\Observability\DrillOutcomeCollectorFactory;
use Vortos\Backup\Pitr\WalArchiveFeeder;
use Vortos\Backup\Pitr\WalArchiveFeederFactory;
use Vortos\Backup\Restore\Driver\Postgres\PostgresPitrRestoreTarget;
use Vortos\Backup\Drill\Driver\Postgres\RecoveringPostgresProvisioner;
use Vortos\Metrics\Contract\MetricsCollectorInterface;
use Vortos\Metrics\Telemetry\FrameworkTelemetry;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Vortos\Backup\Catalog\BackupCatalogReadModelInterface;
use Vortos\Backup\Catalog\BackupCatalogRepositoryInterface;
use Vortos\Backup\Catalog\CatalogManifestWriter;
use Vortos\Backup\Catalog\DbalBackupCatalogReadModel;
use Vortos\Backup\Catalog\RetentionCatalogInterface;
use Vortos\Backup\Catalog\DbalBackupCatalogRepository;
use Vortos\Backup\Console\BackupDrillCommand;
use Vortos\Backup\Console\BackupDrRunbookCommand;
use Vortos\Backup\Console\BackupListCommand;
use Vortos\Backup\Console\BackupReplicateCommand;
use Vortos\Backup\Console\BackupRestoreCommand;
use Vortos\Backup\Console\BackupRetentionCommand;
use Vortos\Backup\Console\BackupRunCommand;
use Vortos\Backup\Console\BackupScheduleCommand;
use Vortos\Backup\Console\BackupVerifyCommand;
use Vortos\Backup\Console\BackupWalArchiveCommand;
use Vortos\Backup\Console\BackupWalRestoreCommand;
use Vortos\Backup\Crypto\EnvelopeStreamCipher;
use Vortos\Backup\DependencyInjection\Compiler\CollectBackupEventSinksPass;
use Vortos\Backup\DependencyInjection\Compiler\CollectBackupStoresPass;
use Vortos\Backup\DependencyInjection\Compiler\CollectBackupTargetsPass;
use Vortos\Backup\DependencyInjection\Compiler\CollectInvariantChecksPass;
use Vortos\Backup\DependencyInjection\Compiler\CollectRestoreTargetsPass;
use Vortos\Backup\Domain\ObjectLockPolicy;
use Vortos\Backup\Domain\RetentionPolicy;
use Vortos\Backup\DR\DrRunbookGenerator;
use Vortos\Backup\DR\RecoveryObjectives;
use Vortos\Backup\Drill\Check\ReferentialIntegrityInvariant;
use Vortos\Backup\Drill\Check\RowCountInvariant;
use Vortos\Backup\Drill\Check\SmokeQueryInvariant;
use Vortos\Backup\Drill\DbalDrillReportStore;
use Vortos\Backup\Drill\DrillEnvironmentProvisionerInterface;
use Vortos\Backup\Drill\DrillReportStoreInterface;
use Vortos\Backup\Drill\DrillRunner;
use Vortos\Backup\Drill\InvariantCheck;
use Vortos\Backup\Driver\Mongo\MongoBackupTarget;
use Vortos\Backup\Driver\Mongo\MongoProcessFactory;
use Vortos\Backup\Driver\ObjectStore\ObjectStoreBackupStore;
use Vortos\Backup\Driver\Postgres\PostgresBackupTarget;
use Vortos\Backup\Driver\Postgres\PostgresProcessFactory;
use Vortos\Backup\Event\BackupEventSinkInterface;
use Vortos\Backup\Event\CompositeBackupEventSink;
use Vortos\Backup\Event\LoggingBackupEventSink;
use Vortos\Backup\Immutability\ImmutabilityVerifier;
use Vortos\Backup\Immutability\ObjectLockProbe;
use Vortos\Backup\Pitr\PitrPreflight;
use Vortos\Backup\Pitr\PostgresWalArchiver;
use Vortos\Backup\Pitr\PostgresWalFetcher;
use Vortos\Backup\Pitr\WalCompressionSettings;
use Vortos\Backup\Port\BackupStoreInterface;
use Vortos\Backup\Port\BackupStoreRegistry;
use Vortos\Backup\Port\BackupStoreResolver;
use Vortos\Backup\Port\BackupTargetInterface;
use Vortos\Backup\Port\BackupTargetRegistry;
use Vortos\Backup\Replication\SecondaryReplicator;
use Vortos\Backup\Restore\Driver\Mongo\MongoRestoreProcessFactory;
use Vortos\Backup\Restore\Driver\Mongo\MongoRestoreTarget;
use Vortos\Backup\Restore\Driver\Postgres\PostgresRestoreProcessFactory;
use Vortos\Backup\Restore\Driver\Postgres\PostgresRestoreTarget;
use Vortos\Backup\Restore\RestoreCoordinator;
use Vortos\Backup\Restore\RestoreTargetInterface;
use Vortos\Backup\Restore\RestoreTargetRegistry;
use Vortos\Backup\Schedule\BackupScheduleRegistry;
use Vortos\Backup\Schedule\CronFragmentGenerator;
use Vortos\Backup\Service\BackupLock;
use Vortos\Backup\Service\BackupRunner;
use Vortos\Backup\Service\EncryptionSeam\EnvelopeStreamTransform;
use Vortos\Backup\Service\EncryptionSeam\IdentityStreamTransform;
use Vortos\Backup\Service\EncryptionSeam\StreamTransformInterface;
use Vortos\Backup\Service\EncryptionSeam\StreamTransformFactoryInterface;
use Vortos\Backup\Service\EncryptionSeam\IdentityStreamTransformFactory;
use Vortos\Backup\Service\EncryptionSeam\EnvelopeStreamTransformFactory;
use Vortos\Backup\Service\IntegrityVerifier;
use Vortos\Backup\Service\RetentionEnforcer;
use Vortos\Backup\Service\SystemClock;
use Vortos\ObjectStore\Contract\ImmediateObjectStoreInterface;
use Vortos\Secrets\Key\KeyProviderInterface;

final class BackupExtension extends Extension
{
    public function getAlias(): string
    {
        return 'vortos_backup';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $projectDir = $container->hasParameter('kernel.project_dir')
            ? (string) $container->getParameter('kernel.project_dir')
            : '%kernel.project_dir%';

        $prefix = $container->hasParameter('vortos.db.framework_table_prefix')
            ? (string) $container->getParameter('vortos.db.framework_table_prefix')
            : 'vortos_';
        $catalogTable = $prefix . 'backup_catalog';
        $drillTable = $prefix . 'backup_drill_report';

        $storeKey = (string) ($_ENV['VORTOS_BACKUP_STORE'] ?? 'object-store');
        // Set only when WAL lives in its own bucket, which the object-store package decides from the
        // SAME env var. Deliberately not `$container->has('vortos_object_store.wal')`: extension
        // load() order is not guaranteed, so that check is a race against registration order — the
        // exact bug that left DeadManDetector unregistered in production for weeks while every
        // schedule quietly lost its alarm. Reading env is order-independent. The Reference below is
        // still safe, because references resolve at compile time, after every extension has loaded.
        $walBucket = trim((string) ($_ENV['OBJECT_STORE_WAL_BUCKET'] ?? ''));
        $walStoreKey = $walBucket === ''
            ? null
            : (trim((string) ($_ENV['VORTOS_BACKUP_WAL_STORE'] ?? '')) ?: 'object-store-wal');
        // Restore points in a bucket of their own, away from the application's uploads. Same
        // load-order reasoning as the WAL bucket above: keyed off the env var the object-store
        // package reads, never off $container->has(), which races with extension registration.
        $backupBucket = trim((string) ($_ENV['OBJECT_STORE_BACKUP_BUCKET'] ?? ''));
        $backupStoreKey = $backupBucket === ''
            ? null
            : (trim((string) ($_ENV['VORTOS_BACKUP_RESTORE_POINT_STORE'] ?? '')) ?: 'object-store-backups');

        // The bucket that was the default before any split — kept under its own name because reads
        // must still be able to reach it. Artifacts written before the split recorded it as their
        // store, and the WAL fetcher has to keep searching it.
        $legacyStoreKey = $storeKey;

        // What NEW restore points are written to. Reads still resolve per artifact from the store it
        // recorded, so everything already in the primary bucket stays readable after the switch —
        // which is the only reason this can be flipped on a live system at all.
        $storeKey = $backupStoreKey ?? $storeKey;

        $keyPrefix = (string) ($_ENV['VORTOS_BACKUP_KEY_PREFIX'] ?? 'backups');
        $lockDir = (string) ($_ENV['VORTOS_BACKUP_LOCK_DIR'] ?? ($projectDir . '/var/backup-locks'));
        // The DR runbook reports this, and it must match reality: encryption is switched on by
        // VORTOS_BACKUP_AGE_PUBLIC_KEY, so reading a separate VORTOS_BACKUP_KEY_PROVIDER (which
        // nothing sets) made every encrypted install report its key provider as "none" — in the one
        // document someone reads during an outage. Derive it from the same signal that wires the
        // cipher; the explicit var stays as an override for non-age providers.
        $keyProviderName = (string) ($_ENV['VORTOS_BACKUP_KEY_PROVIDER'] ?? '');
        if ($keyProviderName === '' && trim((string) ($_ENV['VORTOS_BACKUP_AGE_PUBLIC_KEY'] ?? '')) !== '') {
            $keyProviderName = 'age';
        }
        $drillDsn = (string) ($_ENV['VORTOS_BACKUP_DRILL_DSN'] ?? '');
        // Container-mode drill config. DOCKER_HOST must be the least-privilege socket-proxy endpoint
        // (tcp://docker-socket-proxy:2375) — DockerEngineContainerRuntime refuses a raw socket.
        $drillDockerHost = (string) ($_ENV['VORTOS_BACKUP_DRILL_DOCKER_HOST'] ?? '');
        // Pin to the production server version: a drill against a different major tests a migration
        // you are not planning to perform.
        $drillImage = (string) ($_ENV['VORTOS_BACKUP_DRILL_IMAGE'] ?? 'postgres:18-alpine');
        // The shared network the drill container must join so the backup node can reach it by name.
        $drillNetwork = (string) ($_ENV['VORTOS_BACKUP_DRILL_NETWORK'] ?? '');
        // What each drill container may take from the host it shares with production (ContainerResources):
        // a memory ceiling (e.g. 3g) and a CPU ceiling (e.g. 1.0). Lower CPU priority, a process limit and
        // being first in line for the OOM killer apply regardless.
        $drillResources = new Definition(\Vortos\Backup\Drill\Container\ContainerResources::class);
        $drillResources->setFactory([\Vortos\Backup\Drill\Container\ContainerResources::class, 'forDrill'])
            ->setArguments([(string) ($_ENV['VORTOS_BACKUP_DRILL_MEMORY'] ?? ''), (string) ($_ENV['VORTOS_BACKUP_DRILL_CPUS'] ?? '')]);
        $drillAllowSharedHost = filter_var($_ENV['VORTOS_BACKUP_DRILL_ALLOW_SHARED_HOST'] ?? false, FILTER_VALIDATE_BOOL);
        $primaryDsn = (string) ($_ENV['VORTOS_WRITE_DB_DSN'] ?? '');
        // Tables a restored drill database must contain rows in, comma-separated. Left empty the
        // row_count invariant is a no-op that passes regardless of what was restored.
        $drillRowCountTables = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($_ENV['VORTOS_BACKUP_DRILL_ROW_COUNT_TABLES'] ?? '')),
        ), static fn (string $t): bool => $t !== ''));
        $drillRowCountMinRows = max(1, (int) ($_ENV['VORTOS_BACKUP_DRILL_ROW_COUNT_MIN'] ?? 1));
        // ── Point-in-time drill bounds ──────────────────────────────────────────────────────────
        //
        // A PITR drill replays every WAL segment archived since the base backup it restores, so its
        // duration is a function of how OLD that base is — roughly one segment per minute of elapsed
        // production time on a busy cluster. The default ceiling is deliberately generous (a week of
        // continuous archiving at 60s segment switching is ~10,000 segments) so the guard only fires
        // on a genuinely broken cadence rather than on a slow week; when it does fire it says so as
        // itself, instead of the drill running for hours and being discovered by a timeout.
        $drillPitrMaxSegments = max(1, (int) ($_ENV['VORTOS_BACKUP_DRILL_PITR_MAX_SEGMENTS'] ?? 12000));
        $drillPitrTimeout = max(60, (int) ($_ENV['VORTOS_BACKUP_DRILL_PITR_TIMEOUT_SECONDS'] ?? 5400));
        // Must match the PGDATA of the drill image. PostgreSQL 18's official image places its
        // cluster at /var/lib/postgresql/18/docker; pinning the drill image to 17 or earlier means
        // overriding this, and getting it wrong produces a container that starts an empty cluster
        // beside the restored one rather than an error.
        $drillPitrPgdata = (string) ($_ENV['VORTOS_BACKUP_DRILL_PITR_PGDATA'] ?? '/var/lib/postgresql/18/docker');
        $secondaryStoreName = (string) ($_ENV['VORTOS_BACKUP_SECONDARY_STORE'] ?? '');
        $objectLockDays = (int) ($_ENV['VORTOS_BACKUP_OBJECT_LOCK_DAYS'] ?? 0);
        $objectLockMode = (string) ($_ENV['VORTOS_BACKUP_OBJECT_LOCK_MODE'] ?? 'compliance');
        $defaultEngine = (string) ($_ENV['VORTOS_BACKUP_ENGINE'] ?? '');

        // ── Driver locators + registries ──
        $container->register(CollectBackupTargetsPass::LOCATOR_ID)
            ->addTag('container.service_locator')
            ->setArgument(0, []);
        $container->register(BackupTargetRegistry::class, BackupTargetRegistry::class)
            ->setArgument('$drivers', new Reference(CollectBackupTargetsPass::LOCATOR_ID))
            ->setPublic(false);

        $container->register(CollectBackupStoresPass::LOCATOR_ID)
            ->addTag('container.service_locator')
            ->setArgument(0, []);
        $container->register(BackupStoreRegistry::class, BackupStoreRegistry::class)
            ->setArgument('$drivers', new Reference(CollectBackupStoresPass::LOCATOR_ID))
            ->setPublic(false);

        $container->register(CollectRestoreTargetsPass::LOCATOR_ID)
            ->addTag('container.service_locator')
            ->setArgument(0, []);
        $container->register(RestoreTargetRegistry::class, RestoreTargetRegistry::class)
            ->setArgument('$drivers', new Reference(CollectRestoreTargetsPass::LOCATOR_ID))
            ->setPublic(false);

        $container->registerForAutoconfiguration(BackupTargetInterface::class)->addTag(CollectBackupTargetsPass::TAG);
        $container->registerForAutoconfiguration(BackupStoreInterface::class)->addTag(CollectBackupStoresPass::TAG);
        $container->registerForAutoconfiguration(BackupEventSinkInterface::class)->addTag(CollectBackupEventSinksPass::TAG);
        $container->registerForAutoconfiguration(RestoreTargetInterface::class)->addTag(CollectRestoreTargetsPass::TAG);
        $container->registerForAutoconfiguration(InvariantCheck::class)->addTag(CollectInvariantChecksPass::TAG);

        // ── Default backup target drivers ──
        $container->register(PostgresProcessFactory::class, PostgresProcessFactory::class)
            ->setArgument('$primary', new Reference(Connection::class))
            ->setArgument('$replica', null)
            ->setPublic(false);
        $container->register(PostgresBackupTarget::class, PostgresBackupTarget::class)
            ->setArgument('$processes', new Reference(PostgresProcessFactory::class))
            ->setAutoconfigured(true)
            ->addTag(CollectBackupTargetsPass::TAG)
            ->setPublic(false);

        // The URI carries credentials: resolved from the environment when the service is built (an
        // env placeholder, so a dumped container never holds it) and wrapped as a SecretValue, which
        // the launcher delivers through a 0600 --config file rather than argv.
        $container->setParameter('vortos.backup.mongo_uri_unset', '');
        $container->register(MongoProcessFactory::class, MongoProcessFactory::class)
            ->setArgument('$uri', (new \Symfony\Component\DependencyInjection\Definition(\Vortos\Foundation\Secret\SecretValue::class))
                ->setFactory([\Vortos\Foundation\Secret\SecretValue::class, 'fromString'])
                ->setArguments(['%env(default:vortos.backup.mongo_uri_unset:VORTOS_BACKUP_MONGO_URI)%']))
            ->setPublic(false);
        $container->register(MongoBackupTarget::class, MongoBackupTarget::class)
            ->setArgument('$processes', new Reference(MongoProcessFactory::class))
            ->setAutoconfigured(true)
            ->addTag(CollectBackupTargetsPass::TAG)
            ->setPublic(false);

        $container->register(ObjectStoreBackupStore::class, ObjectStoreBackupStore::class)
            ->setArgument('$objectStore', new Reference(ImmediateObjectStoreInterface::class))
            ->setAutoconfigured(true)
            ->addTag(CollectBackupStoresPass::TAG)
            ->setPublic(false);

        // A second backup store over the WAL bucket. Same class, distinct driver key: the collection
        // pass prefers an explicit key on the tag over the #[AsDriver] attribute, so two instances
        // coexist without either claiming the other's key.
        if ($walStoreKey !== null) {
            $container->register('vortos.backup.store.wal', ObjectStoreBackupStore::class)
                ->setArgument('$objectStore', new Reference('vortos_object_store.wal'))
                ->addTag(CollectBackupStoresPass::TAG, ['key' => $walStoreKey])
                ->setPublic(false);
        }

        // A third backup store over the restore-point bucket, same pattern as the WAL one.
        if ($backupStoreKey !== null) {
            $container->register('vortos.backup.store.backups', ObjectStoreBackupStore::class)
                ->setArgument('$objectStore', new Reference('vortos_object_store.backups'))
                ->addTag(CollectBackupStoresPass::TAG, ['key' => $backupStoreKey])
                ->setPublic(false);
        }

        // Resolves where an artifact belongs (by kind, when writing) and where it already is (by the
        // artifact, when reading). Registered unconditionally so the services below can depend on it;
        // with no WAL store it answers "primary" to everything.
        $container->register(BackupStoreResolver::class, BackupStoreResolver::class)
            ->setArgument('$primaryStoreKey', $storeKey)
            ->setArgument('$walStoreKey', $walStoreKey)
            ->setPublic(false);

        // ── Restore target drivers ──
        $container->register(PostgresRestoreProcessFactory::class, PostgresRestoreProcessFactory::class)
            ->setPublic(false);
        $container->register(PostgresRestoreTarget::class, PostgresRestoreTarget::class)
            ->setArgument('$processes', new Reference(PostgresRestoreProcessFactory::class))
            ->addTag(CollectRestoreTargetsPass::TAG)
            ->setPublic(false);

        $container->register(MongoRestoreProcessFactory::class, MongoRestoreProcessFactory::class)
            ->setPublic(false);
        $container->register(MongoRestoreTarget::class, MongoRestoreTarget::class)
            ->setArgument('$processes', new Reference(MongoRestoreProcessFactory::class))
            ->addTag(CollectRestoreTargetsPass::TAG)
            ->setPublic(false);

        // ── Catalog (append-only DBAL) ──
        $container->register(DbalBackupCatalogRepository::class, DbalBackupCatalogRepository::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setArgument('$table', $catalogTable)
            ->setPublic(false);
        $container->setAlias(BackupCatalogRepositoryInterface::class, DbalBackupCatalogRepository::class)->setPublic(false);

        $container->register(DbalBackupCatalogReadModel::class, DbalBackupCatalogReadModel::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setArgument('$table', $catalogTable)
            ->setPublic(false);
        $container->setAlias(BackupCatalogReadModelInterface::class, DbalBackupCatalogReadModel::class)->setPublic(false);
        $container->setAlias(RetentionCatalogInterface::class, DbalBackupCatalogReadModel::class)->setPublic(false);

        $this->registerFreshnessCollector($container);

        // ── Event seam (Block-17-ready) ──
        $container->register(LoggingBackupEventSink::class, LoggingBackupEventSink::class)
            ->setArgument('$logger', new Reference(LoggerInterface::class))
            ->addTag(CollectBackupEventSinksPass::TAG)
            ->setPublic(false);
        $container->register(CompositeBackupEventSink::class, CompositeBackupEventSink::class)
            ->setArgument('$sinks', [])
            ->setArgument('$logger', new Reference(LoggerInterface::class))
            ->setPublic(false);
        $container->setAlias(BackupEventSinkInterface::class, CompositeBackupEventSink::class)->setPublic(false);

        // ── Engine resolution (fail-closed default) + toolchain doctor (STAGE-F-1) ──
        $container->register(\Vortos\Backup\Domain\EngineResolver::class, \Vortos\Backup\Domain\EngineResolver::class)
            ->setArgument('$configuredDefault', $defaultEngine !== '' ? $defaultEngine : null)
            ->setPublic(false);
        $container->register(\Vortos\Backup\Doctor\BackupToolchainInspector::class, \Vortos\Backup\Doctor\BackupToolchainInspector::class)
            ->setPublic(false);

        // ── Core services ──
        $container->register(SystemClock::class, SystemClock::class)->setPublic(false);
        $container->register(EnvelopeStreamCipher::class, EnvelopeStreamCipher::class)->setPublic(false);
        $container->register(IdentityStreamTransform::class, IdentityStreamTransform::class)->setPublic(false);
        $container->setAlias(StreamTransformInterface::class, IdentityStreamTransform::class)->setPublic(false);

        // ── At-rest encryption (Block 20), selected by configuration ──
        //
        // Historically `StreamTransformInterface` was hard-aliased to the no-op above and
        // `EnvelopeStreamTransform` was never registered at all, so encryption was documented as
        // "seam-ready" while being unreachable from any configuration. The factory seam makes it
        // selectable: the runner asks for a transform once it knows the dump's codec (which the
        // envelope binds into its authenticated header), and the choice is made here.
        //
        // KEY CUSTODY IS DELIBERATELY SEPARATE FROM THE SECRETS STORE. This registers its own
        // AgeKeyProvider keyed on VORTOS_BACKUP_AGE_PUBLIC_KEY rather than reusing the box's
        // VORTOS_SECRETS_AGE_PUBLIC_KEY identity. Reusing it would mean the key that decrypts the
        // backups lives on the machine being backed up: fine against a leaked bucket, worthless
        // against a compromised host, since the attacker would hold both ciphertext and key. Only
        // the PUBLIC key is needed to write backups, so the private identity can — and should —
        // stay off-host entirely, supplied at restore time via the identity env var.
        $container->register(IdentityStreamTransformFactory::class, IdentityStreamTransformFactory::class)
            ->setArgument('$transform', new Reference(IdentityStreamTransform::class))
            ->setPublic(false);

        $backupAgePublicKey = (string) ($_ENV['VORTOS_BACKUP_AGE_PUBLIC_KEY'] ?? '');

        if ($backupAgePublicKey !== '' && class_exists(\Vortos\Secrets\Driver\Age\AgeKeyProvider::class)) {
            $container->register('vortos.backup.key_provider', \Vortos\Secrets\Driver\Age\AgeKeyProvider::class)
                ->setArgument('$publicKey', $backupAgePublicKey)
                ->setArgument('$identitySeedEnvVar', (string) ($_ENV['VORTOS_BACKUP_AGE_IDENTITY_ENV'] ?? 'VORTOS_BACKUP_AGE_IDENTITY'))
                ->setPublic(false);

            $container->register(EnvelopeStreamTransformFactory::class, EnvelopeStreamTransformFactory::class)
                ->setArgument('$keyProvider', new Reference('vortos.backup.key_provider'))
                ->setArgument('$cipher', new Reference(EnvelopeStreamCipher::class))
                ->setArgument('$providerName', 'age')
                ->setPublic(false);

            $container->setAlias(StreamTransformFactoryInterface::class, EnvelopeStreamTransformFactory::class)->setPublic(false);
        } else {
            $container->setAlias(StreamTransformFactoryInterface::class, IdentityStreamTransformFactory::class)->setPublic(false);
        }

        // Whatever wrote the backup has to be what reads it back. When the dedicated backup keypair
        // is configured the read path must resolve THAT provider — the generic KeyProviderInterface
        // is the box's secrets-store identity, a different key entirely, so a restore or drill wired
        // to it looks for a key that was never used and reports "no key provider configured" even on
        // a host holding the correct identity. Falls back to the generic provider when no backup
        // keypair is configured, which is the unencrypted/shared-identity case.
        $backupKeyProviderRef = $container->hasDefinition('vortos.backup.key_provider')
            ? new Reference('vortos.backup.key_provider')
            : new Reference(KeyProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->register(IntegrityVerifier::class, IntegrityVerifier::class)->setPublic(false);
        $container->register(BackupLock::class, BackupLock::class)
            ->setArgument('$lockDir', $lockDir)
            ->setPublic(false);

        // ── R8-6: config/backup.php loader — source of the retention policy, the typed lifecycle
        //    schedules, and (via the worker) the containerized runtime. Deferred to runtime so the
        //    real project dir/env are available and a malformed config fails loudly at boot. ──
        $kernelEnv = $container->hasParameter('kernel.env') ? (string) $container->getParameter('kernel.env') : 'prod';
        $container->register(\Vortos\Backup\Config\BackupConfigLoader::class, \Vortos\Backup\Config\BackupConfigLoader::class)
            ->setArgument('$projectDir', $projectDir)
            ->setArgument('$env', $kernelEnv)
            ->setPublic(false);

        // Retention policy: config/backup.php when present (with cadence-derived hourly), else default.
        $container->register(RetentionPolicy::class, RetentionPolicy::class)
            ->setFactory([new Reference(\Vortos\Backup\Config\BackupConfigLoader::class), 'retentionPolicy'])
            ->setPublic(false);

        // ── Object Lock Policy (if configured) ──
        $lockPolicy = null;
        if ($objectLockDays > 0) {
            $container->register(ObjectLockPolicy::class, ObjectLockPolicy::class)
                ->setArgument('$mode', $objectLockMode)
                ->setArgument('$retentionDays', $objectLockDays)
                ->setPublic(false);
            $lockPolicy = new Reference(ObjectLockPolicy::class);
        }

        $container->register(RetentionEnforcer::class, RetentionEnforcer::class)
            ->setArgument('$readModel', new Reference(RetentionCatalogInterface::class))
            ->setArgument('$repository', new Reference(BackupCatalogRepositoryInterface::class))
            ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$lockPolicy', $lockPolicy)
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$storeResolver', new Reference(BackupStoreResolver::class))
            ->setPublic(false);

        $container->register(BackupRunner::class, BackupRunner::class)
            ->setArgument('$targets', new Reference(BackupTargetRegistry::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$catalog', new Reference(BackupCatalogRepositoryInterface::class))
            ->setArgument('$verifier', new Reference(IntegrityVerifier::class))
            ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
            ->setArgument('$transforms', new Reference(StreamTransformFactoryInterface::class))
            ->setArgument('$lock', new Reference(BackupLock::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$storeKey', $storeKey)
            ->setArgument('$keyPrefix', $keyPrefix)
            ->setArgument('$storeResolver', new Reference(BackupStoreResolver::class))
            ->setPublic(false);

        // ── Restore ──
        $container->register(RestoreCoordinator::class, RestoreCoordinator::class)
            ->setArgument('$targets', new Reference(RestoreTargetRegistry::class))
            ->setArgument('$cipher', new Reference(EnvelopeStreamCipher::class))
            ->setArgument('$keyProvider', $backupKeyProviderRef)
            ->setPublic(false);

        // ── Drill ──
        $container->register(DbalDrillReportStore::class, DbalDrillReportStore::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setArgument('$table', $drillTable)
            ->setPublic(false);
        $container->setAlias(DrillReportStoreInterface::class, DbalDrillReportStore::class)->setPublic(false);

        // The drill's strongest invariant, and it was silently vacuous: registered with no tables, so
        // `check()` short-circuits to pass("no tables configured") and a restore that produced an
        // entirely empty schema still passed the drill. Configure the tables that must be non-empty
        // and it becomes a real assertion about the restored data.
        $container->register(RowCountInvariant::class, RowCountInvariant::class)
            ->setArgument('$tables', $drillRowCountTables)
            ->setArgument('$minRows', $drillRowCountMinRows)
            ->addTag(CollectInvariantChecksPass::TAG)
            ->setPublic(false);
        $container->register(ReferentialIntegrityInvariant::class, ReferentialIntegrityInvariant::class)
            ->addTag(CollectInvariantChecksPass::TAG)
            ->setPublic(false);
        $container->register(SmokeQueryInvariant::class, SmokeQueryInvariant::class)
            ->addTag(CollectInvariantChecksPass::TAG)
            ->setPublic(false);

        // The drill restores a logical dump, which needs no WAL — so a completely broken WAL pipeline
        // produced a PASSING drill. Not hypothetical: switching WAL to gzip-before-encrypt rewrote the
        // whole read path, and the weekly drill would have stayed green whatever that did to
        // recoverability. This asserts the restore_command path separately.
        //
        // Uses the environment from config, not APP_ENV: they differ deliberately ('production' vs
        // 'prod'), and the wrong one finds no segments and passes as "no archived WAL" — a vacuous
        // green, which is the exact failure RowCountInvariant above already had once.
        $container->register(\Vortos\Backup\Drill\Check\WalRestorableInvariantFactory::class, \Vortos\Backup\Drill\Check\WalRestorableInvariantFactory::class)
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\Drill\Check\WalRestorableInvariant::class, \Vortos\Backup\Drill\Check\WalRestorableInvariant::class)
            ->setFactory([new Reference(\Vortos\Backup\Drill\Check\WalRestorableInvariantFactory::class), 'create'])
            ->setArgument('$fetcher', new Reference(PostgresWalFetcher::class))
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->addTag(CollectInvariantChecksPass::TAG)
            ->setPublic(false);

        // Restore drills need an ephemeral-database provisioner, which only binds when one of the two
        // provisioning modes is configured. Registering DrillRunner unconditionally left its
        // $provisioner port unbound and broke every console/worker boot on a stock backup install.
        // Register the whole drill stack only when a mode is selected; the command below stays visible
        // and fails loudly when it is not.
        //
        // Two modes, and the container one is what you want in production:
        //  • CONTAINER (VORTOS_BACKUP_DRILL_DOCKER_HOST) — restore into a disposable, clean Postgres
        //    container. Proves the backup reconstitutes on a *fresh* server, which is the only version
        //    of the question a disaster actually asks, and keeps the restore off the primary entirely.
        //  • SAME-SERVER (VORTOS_BACKUP_DRILL_DSN) — `CREATE DATABASE` on a server you nominate.
        //    Cheap and dependency-free, appropriate for local dev; in production it tends to end up
        //    pointed at the primary, so it now guards on topology rather than on DSN spelling.
        // Container mode wins when both are set.
        if ($drillDockerHost !== '') {
            $container->register(\Vortos\Backup\Drill\Container\DockerEngineContainerRuntime::class)
                ->setArgument('$endpoint', $drillDockerHost)
                ->setPublic(false);
            $container->setAlias(
                \Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class,
                \Vortos\Backup\Drill\Container\DockerEngineContainerRuntime::class,
            )->setPublic(false);

            $container->register(\Vortos\Backup\Drill\Driver\Postgres\ContainerizedDatabaseProvisioner::class)
                ->setArgument('$runtime', new Reference(\Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class))
                ->setArgument('$image', $drillImage)
                ->setArgument('$network', $drillNetwork !== '' ? $drillNetwork : null)
                ->setArgument('$resources', $drillResources)
                ->setPublic(false);
            $container->setAlias(DrillEnvironmentProvisionerInterface::class, \Vortos\Backup\Drill\Driver\Postgres\ContainerizedDatabaseProvisioner::class);

            // ── Point-in-time restore path ──────────────────────────────────────────────────────
            //
            // Registered ONLY in container mode, and that is a correctness gate rather than a
            // convenience. Point-in-time recovery means starting a postmaster over a data directory
            // restored from a base backup; there is no way to do that against the shared ephemeral
            // server the DSN mode nominates, which is usually the production primary. Both halves —
            // the target and the provisioner — are required before DrillRunner will report the
            // capability, so a partial wiring can never advertise a drill it cannot perform.
            // Built through a factory so the catalog environment is resolved at RUNTIME from
            // config/backup.php, never baked in from APP_ENV — the two differ deliberately, and the
            // wrong one makes every WAL lookup miss, which recovery reads as the end of the archive.
            $container->register(WalArchiveFeederFactory::class, WalArchiveFeederFactory::class)
                ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
                ->setPublic(false);

            $container->register(WalArchiveFeeder::class, WalArchiveFeeder::class)
                ->setFactory([new Reference(WalArchiveFeederFactory::class), 'create'])
                ->setArgument('$runtime', new Reference(\Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class))
                ->setArgument('$fetcher', new Reference(PostgresWalFetcher::class))
                ->setArgument('$maxSegments', $drillPitrMaxSegments)
                ->setArgument('$timeoutSeconds', $drillPitrTimeout)
                ->setPublic(false);

            $container->register(PostgresPitrRestoreTarget::class, PostgresPitrRestoreTarget::class)
                ->setArgument('$runtime', new Reference(\Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class))
                ->setArgument('$feeder', new Reference(WalArchiveFeeder::class))
                ->addTag(CollectRestoreTargetsPass::TAG)
                ->setPublic(false);

            $container->register(RecoveringPostgresProvisioner::class, RecoveringPostgresProvisioner::class)
                ->setArgument('$runtime', new Reference(\Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class))
                // The connection the backups are taken through: a physical restore reproduces that
                // cluster exactly, so its roles and database name are the only ones that will exist.
                ->setArgument('$source', new Reference(Connection::class))
                ->setArgument('$image', $drillImage)
                ->setArgument('$network', $drillNetwork !== '' ? $drillNetwork : null)
                ->setArgument('$resources', $drillResources)
                ->setArgument('$pgdata', $drillPitrPgdata)
                ->setPublic(false);

            // ── pgBackRest (config/backup.php ->pgBackRest()) ─────────────────────────────────────
            //
            // Only where the Docker API proxy is: pgBackRest runs inside the database container, and this
            // node drives it there with exec — it never holds the repository credential. Built by a
            // factory from the declaration at runtime; each service is null when pgBackRest is undeclared.
            $container->setAlias(\Vortos\Backup\Drill\Container\ContainerExecInterface::class, \Vortos\Backup\Drill\Container\DockerEngineContainerRuntime::class)
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PgBackRestFactory::class, \Vortos\Backup\PgBackRest\PgBackRestFactory::class)
                ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PgBackRestClient::class, \Vortos\Backup\PgBackRest\PgBackRestClient::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'client'])
                ->setArgument('$docker', new Reference(\Vortos\Backup\Drill\Container\ContainerExecInterface::class))
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PromotedServerProbeInterface::class, \Vortos\Backup\PgBackRest\PdoPromotedServerProbe::class)
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PgBackRestDrill::class, \Vortos\Backup\PgBackRest\PgBackRestDrill::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'drill'])
                ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class))
                ->setArgument('$runtime', new Reference(\Vortos\Backup\Drill\Container\ContainerRuntimeInterface::class))
                ->setArgument('$probe', new Reference(\Vortos\Backup\PgBackRest\PromotedServerProbeInterface::class))
                ->setArgument('$source', new Reference(Connection::class))
                ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
                ->setArgument('$reports', new Reference(DrillReportStoreInterface::class))
                ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
                ->setArgument('$clock', new Reference(SystemClock::class))
                // The same invariants as every other drill (CollectInvariantChecksPass fills this).
                ->setArgument('$invariantChecks', [])
                ->setArgument('$network', $drillNetwork !== '' ? $drillNetwork : null)
                ->setArgument('$resources', $drillResources)
                ->setArgument('$timeoutSeconds', $drillPitrTimeout)
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PgBackRestLifecycle::class, \Vortos\Backup\PgBackRest\PgBackRestLifecycle::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'lifecycle'])
                ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class))
                ->setArgument('$drill', new Reference(\Vortos\Backup\PgBackRest\PgBackRestDrill::class))
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\ArchiveQueueWatch::class, \Vortos\Backup\PgBackRest\ArchiveQueueWatch::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'archiveQueueWatch'])
                ->setArgument('$archiver', new Reference(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class))
                ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
                ->setArgument('$primary', new Reference(\Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class))
                ->setArgument('$state', new Reference(\Vortos\Backup\Runtime\ScheduleStateStoreInterface::class))
                ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
                ->setPublic(false);
            $container->register(\Vortos\Backup\PgBackRest\PgBackRestWalCopier::class, \Vortos\Backup\PgBackRest\PgBackRestWalCopier::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'walCopier'])
                ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class))
                ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
                ->setPublic(false);
            $container->register('vortos.backup.pgbackrest.anchor_reader', \Vortos\Backup\DR\PitrAnchorReaderInterface::class)
                ->setFactory([new Reference(\Vortos\Backup\PgBackRest\PgBackRestFactory::class), 'anchorReader'])
                ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class))
                ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
                ->setPublic(false);
        } elseif ($drillDsn !== '') {
            $container->register(\Vortos\Backup\Drill\Driver\Postgres\EphemeralDatabaseProvisioner::class)
                ->setArgument('$drillDsn', $drillDsn)
                // Hand the guard the real write-DB connection so it can compare topology instead of
                // pattern-matching the DSN string (which passed a production primary in practice).
                ->setArgument('$primaryDsn', $primaryDsn !== '' ? $primaryDsn : null)
                ->setArgument('$allowSharedHost', $drillAllowSharedHost)
                ->setPublic(false);
            $container->setAlias(DrillEnvironmentProvisionerInterface::class, \Vortos\Backup\Drill\Driver\Postgres\EphemeralDatabaseProvisioner::class);
        }

        if ($drillDockerHost !== '' || $drillDsn !== '') {

            $container->register(DrillRunner::class, DrillRunner::class)
                ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
                ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
                ->setArgument('$restoreCoordinator', new Reference(RestoreCoordinator::class))
                ->setArgument('$provisioner', new Reference(DrillEnvironmentProvisionerInterface::class))
                ->setArgument('$reportStore', new Reference(DrillReportStoreInterface::class))
                ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
                ->setArgument('$clock', new Reference(SystemClock::class))
                ->setArgument('$invariantChecks', [])
                ->setArgument('$storeKey', $storeKey)
                ->setArgument('$objectives', new Reference(RecoveryObjectives::class))
                ->setArgument('$keyProvider', $backupKeyProviderRef)
                // Null unless container-mode drills are configured, which is what makes
                // "can this installation do point-in-time recovery?" a question with an honest
                // answer rather than an assumption.
                ->setArgument('$pitrProvisioner', $container->has(RecoveringPostgresProvisioner::class)
                    ? new Reference(RecoveringPostgresProvisioner::class)
                    : null)
                ->setPublic(false);
        }

        // ── Replication (3-2-1) ──
        $secondaryRef = ($secondaryStoreName !== '' && $container->has($secondaryStoreName))
            ? new Reference($secondaryStoreName)
            : null;
        $container->register(SecondaryReplicator::class, SecondaryReplicator::class)
            ->setArgument('$secondaryStore', $secondaryRef)
            ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setPublic(false);

        // ── Immutability ──
        $container->register(ImmutabilityVerifier::class, ImmutabilityVerifier::class)->setPublic(false);
        $container->register(ObjectLockProbe::class, ObjectLockProbe::class)->setPublic(false);

        // ── DR ──
        // Declared in config/backup.php, never read from the environment with a fallback: the former
        // VORTOS_BACKUP_RPO_SECONDS / _RTO_SECONDS defaulted to 300 / 1800 when unset, so an installation
        // could hold an objective nobody chose. Resolving this service without a declaration throws.
        $container->register(RecoveryObjectives::class, RecoveryObjectives::class)
            ->setFactory([new Reference(\Vortos\Backup\Config\BackupConfigLoader::class), 'recoveryObjectives'])
            ->setPublic(false);

        $container->register(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class, \Vortos\Backup\DR\PgStatArchiverStatusReader::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);

        // RC-5: where the running cluster's configuration comes from, held to the file declared in
        // config/backup.php (->postgresConfigFile). Names and sources only; never a setting value.
        $container->register(\Vortos\Backup\DR\PostgresSettingsReaderInterface::class, \Vortos\Backup\DR\PgSettingsReader::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);

        $driftFactory = $container->register(\Vortos\Backup\DR\PostgresConfigDriftInspectorFactory::class, \Vortos\Backup\DR\PostgresConfigDriftInspectorFactory::class)
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setPublic(false);

        // Settings the database role model declares are that model's, checked by database-role-conformance.
        if (class_exists(\Vortos\Persistence\Access\DeclaredDatabaseRoles::class) && class_exists(\Vortos\Migration\Access\DatabaseRoleKind::class)) {
            $container->register(\Vortos\Backup\DR\GovernedRoleSettings::class, \Vortos\Backup\DR\GovernedRoleSettings::class)
                ->setArgument('$declared', new Reference(\Vortos\Persistence\Access\DeclaredDatabaseRoles::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
                ->setPublic(false);
            $driftFactory->setArgument('$governedRoleSettings', new Reference(\Vortos\Backup\DR\GovernedRoleSettings::class));
        }

        $container->register(\Vortos\Backup\DR\PostgresConfigDriftInspector::class, \Vortos\Backup\DR\PostgresConfigDriftInspector::class)
            ->setFactory([new Reference(\Vortos\Backup\DR\PostgresConfigDriftInspectorFactory::class), 'create'])
            ->setArgument('$reader', new Reference(\Vortos\Backup\DR\PostgresSettingsReaderInterface::class))
            ->setPublic(false);

        // FB-65: a WAL file name is a position only at the cluster's real wal_segment_size, fixed per cluster at
        // initdb. Read by the WAL efficiency probe and by everything pgBackRest that measures WAL distance.
        $container->register(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class, \Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class, \Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class)
            ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$archiver', new Reference(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class))
            ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$evaluator', new Reference(\Vortos\Backup\Runtime\CronDueEvaluator::class))
            ->setPublic(false);
        // The off-site copy, judged on its own schedules and archive, plus its bucket's lock read back
        // from the provider (->pgBackRest(offsite: ...)). Undeclared where there is no off-site copy.
        $container->register(\Vortos\Backup\Immutability\OffsiteImmutabilityAuditorInterface::class, \Vortos\Backup\Immutability\S3ObjectLockAuditor::class)
            ->setPublic(false);
        $container->register('vortos.backup.pgbackrest.offsite_inspector', \Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class)
            ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$archiver', new Reference(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class))
            ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$evaluator', new Reference(\Vortos\Backup\Runtime\CronDueEvaluator::class))
            ->setArgument('$role', \Vortos\Backup\PgBackRest\PgBackRestRepositoryRole::Offsite)
            ->setArgument('$immutability', new Reference(\Vortos\Backup\Immutability\OffsiteImmutabilityAuditorInterface::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\Console\BackupPgBackRestCommand::class, \Vortos\Backup\Console\BackupPgBackRestCommand::class)
            ->setArgument('$client', new Reference(\Vortos\Backup\PgBackRest\PgBackRestClient::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$drill', new Reference(\Vortos\Backup\PgBackRest\PgBackRestDrill::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$inspector', new Reference(\Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class))
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setArgument('$offsiteInspector', new Reference('vortos.backup.pgbackrest.offsite_inspector'))
            ->addTag('console.command')->setPublic(false);

        $container->register(\Vortos\Backup\Console\BackupPgBackRestWalCopyCommand::class, \Vortos\Backup\Console\BackupPgBackRestWalCopyCommand::class)
            ->setArgument('$copier', new Reference(\Vortos\Backup\PgBackRest\PgBackRestWalCopier::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->addTag('console.command')->setPublic(false);

        $container->register(\Vortos\Backup\DR\RecoveryObjectivesInspectorFactory::class, \Vortos\Backup\DR\RecoveryObjectivesInspectorFactory::class)
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\DR\RecoveryObjectivesInspector::class, \Vortos\Backup\DR\RecoveryObjectivesInspector::class)
            ->setFactory([new Reference(\Vortos\Backup\DR\RecoveryObjectivesInspectorFactory::class), 'create'])
            ->setArgument('$archiver', new Reference(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class))
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$wal', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$drills', new Reference(DrillReportStoreInterface::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$evaluator', new Reference(\Vortos\Backup\Runtime\CronDueEvaluator::class))
            ->setArgument('$anchors', new Reference('vortos.backup.pgbackrest.anchor_reader', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setPublic(false);

        $container->register('vortos.backup.declared_schedules', 'array')
            ->setFactory([new Reference(\Vortos\Backup\Config\BackupConfigLoader::class), 'schedules'])
            ->setPublic(false);

        $container->register(DrRunbookGenerator::class, DrRunbookGenerator::class)
            ->setArgument('$objectives', new Reference(RecoveryObjectives::class))
            ->setArgument('$lockPolicy', $lockPolicy)
            ->setArgument('$reportStore', new Reference(DrillReportStoreInterface::class))
            ->setArgument('$primaryStore', $storeKey)
            ->setArgument('$secondaryStore', $secondaryStoreName !== '' ? $secondaryStoreName : null)
            ->setArgument('$keyProviderName', $keyProviderName !== '' ? $keyProviderName : 'none')
            // Real declared schedules and retention, so the runbook cannot advertise a drill cadence
            // the app never configured.
            ->setArgument('$schedules', new Reference('vortos.backup.declared_schedules'))
            ->setArgument('$retentionPolicy', new Reference(RetentionPolicy::class))
            ->setArgument('$identityEnvVar', (string) ($_ENV['VORTOS_BACKUP_AGE_IDENTITY_ENV'] ?? 'VORTOS_BACKUP_AGE_IDENTITY'))
            ->setPublic(false);

        // ── Catalog manifest (D9 self-recovery) ──
        $container->register(CatalogManifestWriter::class, CatalogManifestWriter::class)
            ->setArgument('$readModel', new Reference(BackupCatalogReadModelInterface::class))
            ->setPublic(false);

        // ── PITR ──
        // Resolved at RUNTIME through the loader, not read from env here, so config/backup.php is
        // the single answer to "what is WAL compressed with" and the env vars stay a true override
        // rather than a second, silently-winning source. Same shape as the retention policy above.
        $container->register('vortos.backup.wal_compression', WalCompressionSettings::class)
            ->setFactory([new Reference(\Vortos\Backup\Config\BackupConfigLoader::class), 'walCompression'])
            ->setArgument('$codecFallback', $_ENV['VORTOS_BACKUP_WAL_CODEC'] ?? null)
            ->setArgument('$levelFallback', $_ENV['VORTOS_BACKUP_WAL_LEVEL'] ?? null)
            ->setPublic(false);

        $container->register(PostgresWalArchiver::class, PostgresWalArchiver::class)
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$catalog', new Reference(BackupCatalogRepositoryInterface::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$storeKey', $walStoreKey ?? $storeKey)
            ->setArgument('$keyPrefix', $keyPrefix)
            // WAL rides the SAME encryption seam as base backups. Shipping segments in plaintext
            // while encrypting the bases they replay onto protected almost nothing: a WAL stream
            // carries every row change, so segments alone reconstruct the database.
            ->setArgument('$transforms', new Reference(StreamTransformFactoryInterface::class))
            ->setArgument('$cipher', new Reference(EnvelopeStreamCipher::class))
            ->setArgument('$keyProvider', $backupKeyProviderRef)
            // Compression is a WRITE-side setting only. The fetcher deliberately takes no codec:
            // it detects one per segment from the bytes, because a store holds segments from both
            // sides of the day this was switched on and a recovery routinely spans that instant.
            ->setArgument('$compression', new Reference('vortos.backup.wal_compression'))
            ->setPublic(false);
        // The read counterpart of the archiver. Encrypting WAL without a decrypting fetch would
        // make recovery replay ciphertext, so these two are registered together on purpose.
        $container->register(PostgresWalFetcher::class, PostgresWalFetcher::class)
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            // EVERY store, newest first — never just the one WAL currently ships to. A recovery
            // spans the instant the split was introduced, and a fetcher that only knew the new
            // bucket would report the archive as ending there and stop replaying, silently
            // recovering to the wrong point in time.
            // EVERY configured store, newest first, and de-duplicated. Dropping the pre-split
            // primary here is the subtle way to break a recovery: segments archived before the WAL
            // split recorded that bucket, and a fetcher that cannot see it does not error — Postgres
            // reads a miss as "the archive ends here" and stops replaying, reporting a successful
            // recovery to the wrong point in time.
            ->setArgument('$storeKeys', array_values(array_unique(array_filter([$walStoreKey, $storeKey, $legacyStoreKey]))))
            ->setArgument('$keyPrefix', $keyPrefix)
            ->setArgument('$cipher', new Reference(EnvelopeStreamCipher::class))
            ->setArgument('$keyProvider', $backupKeyProviderRef)
            ->setPublic(false);
        $container->register(PitrPreflight::class, PitrPreflight::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);

        // ── Schedule ──
        // R8-6: the registry is now populated from config/backup.php (typed backup/retention/drill
        // schedules), via the loader factory. Empty when no config file is present.
        $container->register(BackupScheduleRegistry::class, BackupScheduleRegistry::class)
            ->setFactory([new Reference(\Vortos\Backup\Config\BackupConfigLoader::class), 'scheduleRegistry'])
            ->setPublic(false);
        $container->register(CronFragmentGenerator::class, CronFragmentGenerator::class)->setPublic(false);

        // ── R8-6: containerized backup worker (A8) — the framework-owned runtime that fires the whole
        //    declared lifecycle on its crons, replacing host cron on a lean deploy. ──
        //
        // DEPLOY REQUIREMENT: this path must be on storage that outlives the container. It is the
        // worker's watermark; losing it is a cold start. Since alpha-258 a cold start runs the
        // schedule once rather than going silent (see BackupWorker::isDue()), so an ephemeral path
        // degrades to "one extra backup per container recreate" instead of the silent 15-day outage it
        // caused in production on 2026-07-07 — but it should still be a mounted volume.
        $container->register(\Vortos\Backup\Runtime\ScheduleStateStoreInterface::class, \Vortos\Backup\Runtime\FileScheduleStateStore::class)
            ->setArgument('$path', $projectDir . '/var/backup-schedule-state.json')
            ->setPublic(false);

        // ── Freshness: the catalog-derived dead-man check (the counterpart to `backup.failed`) ──
        $container->register(\Vortos\Backup\Schedule\CadenceInterval::class, \Vortos\Backup\Schedule\CadenceInterval::class)
            ->setArgument('$evaluator', new Reference(\Vortos\Backup\Runtime\CronDueEvaluator::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\Health\BackupFreshnessInspector::class, \Vortos\Backup\Health\BackupFreshnessInspector::class)
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$cadence', new Reference(\Vortos\Backup\Schedule\CadenceInterval::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\Console\BackupFreshnessCommand::class, \Vortos\Backup\Console\BackupFreshnessCommand::class)
            ->setArgument('$inspector', new Reference(\Vortos\Backup\Health\BackupFreshnessInspector::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
            ->addTag('console.command')->setPublic(false);

        // Only when vortos-health is installed — vortos-backup must not hard-depend on it. The probe
        // is MONITORING kind, so it reaches /health/monitor and the off-host monitor tick without ever
        // being able to fail a readiness gate or roll back a deploy.
        if (interface_exists(\Vortos\Health\Probe\HealthProbeInterface::class)) {
            $container->register(\Vortos\Backup\Health\BackupFreshnessProbe::class, \Vortos\Backup\Health\BackupFreshnessProbe::class)
                ->setArgument('$inspector', new Reference(\Vortos\Backup\Health\BackupFreshnessInspector::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);

            // Cost, not success. Freshness above answers "did WAL arrive"; this answers "did it
            // arrive at a sane size" — the question that went unasked while 443 GB of 98.8%-padding
            // segments accumulated with every other signal green. Thresholds are overridable
            // because the budget is a property of the workload, not of the framework.
            // FB-65: the ratio is only honest against the cluster's real wal_segment_size, which is fixed
            // per cluster at initdb. Dividing by an assumed 16 MiB made an uncompressed 2 MiB archive read
            // as 8x compressed, and the regression alarm could not fire.

            $container->register(\Vortos\Backup\Health\WalEfficiencyProbeFactory::class, \Vortos\Backup\Health\WalEfficiencyProbeFactory::class)
                ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
                ->setPublic(false);

            $container->register(\Vortos\Backup\Health\WalEfficiencyProbe::class, \Vortos\Backup\Health\WalEfficiencyProbe::class)
                // Factory, not a literal environment: the catalog is written under 'production'
                // while APP_ENV is 'prod', and hardcoding the wrong one is how the freshness gauge
                // came to silently measure an empty set.
                ->setFactory([new Reference(\Vortos\Backup\Health\WalEfficiencyProbeFactory::class), 'create'])
                ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
                ->setArgument('$clock', new Reference(SystemClock::class))
                ->setArgument('$minCompressionRatio', (float) ($_ENV['VORTOS_BACKUP_WAL_MIN_RATIO'] ?? 4.0))
                ->setArgument('$maxDailyBytes', (int) ($_ENV['VORTOS_BACKUP_WAL_DAILY_BUDGET_BYTES'] ?? 5 * 1024 * 1024 * 1024))
                ->setArgument('$segmentSize', new Reference(\Vortos\Backup\Health\PgSettingsWalFileSizeResolver::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);

            // The declared objectives, held continuously. Freshness says a backup arrived and the drill
            // says it restored; neither says whether a recovery would lose less than the RPO or finish
            // inside the RTO, which is the promise. Both page through health_probe_failing rules, and
            // `alerts.recovery_objectives_covered` refuses a deploy that declares objectives without them.
            // pgBackRest's repository, judged from its own report. Pages through a health_probe_failing rule;
            // reports Warn (never Fail) where pgBackRest is not declared.
            $container->register(\Vortos\Backup\Health\PgBackRestRepositoryProbe::class, \Vortos\Backup\Health\PgBackRestRepositoryProbe::class)
                ->setArgument('$inspector', new Reference(\Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);
            $container->register(\Vortos\Backup\Health\PgBackRestOffsiteRepositoryProbe::class, \Vortos\Backup\Health\PgBackRestOffsiteRepositoryProbe::class)
                ->setArgument('$inspector', new Reference('vortos.backup.pgbackrest.offsite_inspector'))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);

            $container->register(\Vortos\Backup\Health\RecoveryPointObjectiveProbe::class, \Vortos\Backup\Health\RecoveryPointObjectiveProbe::class)
                ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\RecoveryObjectivesInspector::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);

            $container->register(\Vortos\Backup\Health\RecoveryTimeObjectiveProbe::class, \Vortos\Backup\Health\RecoveryTimeObjectiveProbe::class)
                ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\RecoveryObjectivesInspector::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);

            // RC-5: the running cluster configured by exactly the declared file. Pages through a
            // health_probe_failing rule; `alerts.postgres_config_drift_covered` refuses a deploy that declares
            // the file without one.
            $container->register(\Vortos\Backup\Health\PostgresConfigDriftProbe::class, \Vortos\Backup\Health\PostgresConfigDriftProbe::class)
                ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\PostgresConfigDriftInspector::class))
                ->addTag(\Vortos\Health\DependencyInjection\Compiler\CollectHealthProbesPass::TAG)
                ->setPublic(false);
        }

        $container->register(\Vortos\Backup\Runtime\CronDueEvaluator::class, \Vortos\Backup\Runtime\CronDueEvaluator::class)
            ->setPublic(false);

        $lifecycleRunner = $container->register(\Vortos\Backup\Runtime\BackupLifecycleRunner::class, \Vortos\Backup\Runtime\BackupLifecycleRunner::class)
            ->setArgument('$backupRunner', new Reference(BackupRunner::class))
            ->setArgument('$retentionEnforcer', new Reference(RetentionEnforcer::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$retentionPolicy', new Reference(RetentionPolicy::class))
            ->setArgument('$storeKey', $storeKey)
            ->setArgument('$drillRunner', new Reference(DrillRunner::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$pgBackRest', new Reference(\Vortos\Backup\PgBackRest\PgBackRestLifecycle::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setPublic(false);
        $container->setAlias(\Vortos\Backup\Runtime\BackupLifecycleRunnerInterface::class, \Vortos\Backup\Runtime\BackupLifecycleRunner::class)->setPublic(false);

        // RC-10: PostgreSQL 18 strands archive_timeout for a whole checkpoint_timeout after every clean start; the
        // always-on backup runtime wakes the checkpointer when (and only when) that is what is happening. No config
        // switch: whether there is a timer to keep is read from the server (archive_mode, archive_timeout, recovery),
        // and a connection that is not a PostgreSQL primary stays silent.
        $container->register(\Vortos\Backup\Pitr\CheckpointerTimersReaderInterface::class, \Vortos\Backup\Pitr\PgCheckpointerTimersReader::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);
        $container->register(\Vortos\Backup\Pitr\CheckpointRequesterInterface::class, \Vortos\Backup\Pitr\DbalCheckpointRequester::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);
        $container->register(\Vortos\Backup\Pitr\CheckpointerWaker::class, \Vortos\Backup\Pitr\CheckpointerWaker::class)
            ->setArgument('$timers', new Reference(\Vortos\Backup\Pitr\CheckpointerTimersReaderInterface::class))
            ->setArgument('$archiver', new Reference(\Vortos\Backup\DR\ArchiverStatusReaderInterface::class))
            ->setArgument('$requester', new Reference(\Vortos\Backup\Pitr\CheckpointRequesterInterface::class))
            ->setPublic(false);

        $container->register(\Vortos\Backup\Runtime\BackupWorker::class, \Vortos\Backup\Runtime\BackupWorker::class)
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$runner', new Reference(\Vortos\Backup\Runtime\BackupLifecycleRunnerInterface::class))
            ->setArgument('$state', new Reference(\Vortos\Backup\Runtime\ScheduleStateStoreInterface::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$events', new Reference(BackupEventSinkInterface::class))
            ->setArgument('$evaluator', new Reference(\Vortos\Backup\Runtime\CronDueEvaluator::class))
            ->setArgument('$checkpointerWaker', new Reference(\Vortos\Backup\Pitr\CheckpointerWaker::class))
            ->setArgument('$failures', new Reference(\Vortos\Backup\Runtime\BackupRunFailureLogInterface::class))
            ->setArgument('$archiveQueue', new Reference(\Vortos\Backup\PgBackRest\ArchiveQueueWatch::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setPublic(false);

        // Each failed attempt's reason, kept past the log window (default 90 days; pruned as rows are added).
        $failureRetentionDays = (int) ($_ENV['VORTOS_BACKUP_FAILURE_RETENTION_DAYS'] ?? 90);
        $container->register(\Vortos\Backup\Runtime\DbalBackupRunFailureLog::class, \Vortos\Backup\Runtime\DbalBackupRunFailureLog::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setArgument('$table', $prefix . 'backup_run_failure')
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->setArgument('$retentionDays', $failureRetentionDays > 0 ? $failureRetentionDays : 90)
            ->setPublic(false);
        $container->setAlias(\Vortos\Backup\Runtime\BackupRunFailureLogInterface::class, \Vortos\Backup\Runtime\DbalBackupRunFailureLog::class)->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupFailuresCommand::class, \Vortos\Backup\Console\BackupFailuresCommand::class)
            ->setArgument('$failures', new Reference(\Vortos\Backup\Runtime\BackupRunFailureLogInterface::class))
            ->addTag('console.command')->setPublic(false);

        $container->register(\Vortos\Backup\Console\BackupWorkerCommand::class, \Vortos\Backup\Console\BackupWorkerCommand::class)
            ->setArgument('$worker', new Reference(\Vortos\Backup\Runtime\BackupWorker::class))
            ->setArgument('$clock', new Reference(SystemClock::class))
            ->addTag('console.command')->setPublic(false);

        // R8-6 (A8): emit the backup worker as a supervisord program so vortos-docker manages it like
        // any other worker — but ONLY when the app opts in (VORTOS_BACKUP_WORKER_SUPERVISED=true, set
        // on the backup-role image), so it is never forced onto the lean app/worker colors that lack
        // the DB client. Guarded by class_exists so vortos-backup does not hard-depend on vortos-docker.
        if (self::envFlag($_ENV['VORTOS_BACKUP_WORKER_SUPERVISED'] ?? null)
            && class_exists(\Vortos\Docker\Worker\WorkerProcessDefinition::class)
        ) {
            $container->register('vortos.backup.worker_process', \Vortos\Docker\Worker\WorkerProcessDefinition::class)
                ->setArgument('$name', 'backup-worker')
                ->setArgument('$command', 'php bin/console vortos:backup:worker')
                ->setArgument('$description', 'Vortos containerized backup lifecycle (backup/retention/drill)')
                ->setArgument('$stopwaitsecs', 300)
                ->setArgument('$drainDeadline', 25)
                ->addTag(\Vortos\Docker\DependencyInjection\DockerExtension::WORKER_TAG)
                ->setPublic(false);
            // Beside it, never inside it: an off-site backup waits for WAL this copies. Idles where nothing
            // is copied (no off-site repository fed by copy).
            $container->register('vortos.backup.pgbackrest_wal_copy_process', \Vortos\Docker\Worker\WorkerProcessDefinition::class)
                ->setArgument('$name', 'backup-wal-copy')
                ->setArgument('$command', 'php bin/console vortos:backup:pgbackrest-wal-copy --interval=30')
                ->setArgument('$description', 'Vortos off-site WAL copy (pgBackRest primary to off-site repository)')
                ->setArgument('$stopwaitsecs', 330)
                ->setArgument('$drainDeadline', 25)
                ->addTag(\Vortos\Docker\DependencyInjection\DockerExtension::WORKER_TAG)
                ->setPublic(false);
        }

        // ── Console ──
        $container->register(\Vortos\Backup\Doctor\ReplicationAccessInspector::class, \Vortos\Backup\Doctor\ReplicationAccessInspector::class)
            ->setPublic(false);
        $container->register(BackupRunCommand::class, BackupRunCommand::class)
            ->setArgument('$runner', new Reference(BackupRunner::class))
            ->setArgument('$engineResolver', new Reference(\Vortos\Backup\Domain\EngineResolver::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupDoctorCommand::class, \Vortos\Backup\Console\BackupDoctorCommand::class)
            ->setArgument('$engineResolver', new Reference(\Vortos\Backup\Domain\EngineResolver::class))
            ->setArgument('$inspector', new Reference(\Vortos\Backup\Doctor\BackupToolchainInspector::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$storeKey', $storeKey)
            ->setArgument('$connection', new Reference(Connection::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            // Replication access is only meaningful when physical_base backups are declared, so the
            // declared kinds and the DSN are passed in rather than discovered — the check must stay
            // silent for a logical-dump-only setup instead of gating on a capability it never uses.
            ->setArgument('$replication', new Reference(\Vortos\Backup\Doctor\ReplicationAccessInspector::class))
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$dsn', (string) ($_ENV['VORTOS_WRITE_DB_DSN'] ?? ''))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupListCommand::class, BackupListCommand::class)
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupRetentionCommand::class, BackupRetentionCommand::class)
            ->setArgument('$enforcer', new Reference(RetentionEnforcer::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$defaultPolicy', new Reference(RetentionPolicy::class))
            ->setArgument('$storeKey', $storeKey)
            ->addTag('console.command')->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupPitrRetireCommand::class, \Vortos\Backup\Console\BackupPitrRetireCommand::class)
            ->setArgument('$enforcer', new Reference(RetentionEnforcer::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$storeKey', $storeKey)
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$repository', new Reference(\Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector::class))
            ->setArgument('$drills', new Reference(DrillReportStoreInterface::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupVerifyCommand::class, BackupVerifyCommand::class)
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$verifier', new Reference(IntegrityVerifier::class))
            ->setArgument('$storeKey', $storeKey)
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupWalArchiveCommand::class, BackupWalArchiveCommand::class)
            ->setArgument('$archiver', new Reference(PostgresWalArchiver::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupWalRestoreCommand::class, BackupWalRestoreCommand::class)
            ->setArgument('$fetcher', new Reference(PostgresWalFetcher::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupScheduleCommand::class, BackupScheduleCommand::class)
            ->setArgument('$schedules', new Reference(BackupScheduleRegistry::class))
            ->setArgument('$generator', new Reference(CronFragmentGenerator::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupDrillCommand::class, BackupDrillCommand::class)
            ->setArgument('$runner', new Reference(DrillRunner::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupReplicateCommand::class, BackupReplicateCommand::class)
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$replicator', new Reference(SecondaryReplicator::class))
            ->setArgument('$storeKey', $storeKey)
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupRestoreCommand::class, BackupRestoreCommand::class)
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$stores', new Reference(BackupStoreRegistry::class))
            ->setArgument('$coordinator', new Reference(RestoreCoordinator::class))
            ->setArgument('$storeKey', $storeKey)
            ->addTag('console.command')->setPublic(false);
        $container->register(BackupDrRunbookCommand::class, BackupDrRunbookCommand::class)
            ->setArgument('$generator', new Reference(DrRunbookGenerator::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupObjectivesCommand::class, \Vortos\Backup\Console\BackupObjectivesCommand::class)
            ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\RecoveryObjectivesInspector::class))
            ->addTag('console.command')->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupPostgresConfigCommand::class, \Vortos\Backup\Console\BackupPostgresConfigCommand::class)
            ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\PostgresConfigDriftInspector::class))
            ->addTag('console.command')->setPublic(false);

        // Containerized PITR (WAL-shipping) recipe generator (P3-1).
        $container->register(\Vortos\Backup\Pitr\ContainerizedPitrRecipe::class, \Vortos\Backup\Pitr\ContainerizedPitrRecipe::class)
            ->setPublic(false);
        $container->register(\Vortos\Backup\Console\BackupPitrRecipeCommand::class, \Vortos\Backup\Console\BackupPitrRecipeCommand::class)
            ->setArgument('$recipe', new Reference(\Vortos\Backup\Pitr\ContainerizedPitrRecipe::class))
            ->setArgument('$projectDir', $projectDir)
            ->addTag('console.command')->setPublic(false);
    }

    private static function envFlag(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return filter_var($value, \FILTER_VALIDATE_BOOL);
    }

    /**
     * Backup freshness gauges. Registered only when vortos-metrics is installed; tagged as an
     * ordinary metrics collector so whatever already drives the operational collectors — the
     * Prometheus scrape, or the framework's scheduled collect under a push adapter — refreshes it
     * too. No driver of its own, and nothing for an app to remember to wire.
     */
    private function registerFreshnessCollector(ContainerBuilder $container): void
    {
        if (!interface_exists(MetricsCollectorInterface::class)) {
            return;
        }

        $container->register(BackupFreshnessCollectorFactory::class, BackupFreshnessCollectorFactory::class)
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setPublic(false);

        // Engines and environment come from config/backup.php, not from APP_ENV. The catalog is
        // written under DefaultEnvironment::NAME ('production') to match the deploy manifests, so
        // filtering by APP_ENV ('prod') matched no rows and the gauge reported "no backup at all"
        // on an installation with thousands of artifacts. Same reasoning for engines: reporting a
        // hardcoded Mongo alongside Postgres invents a permanently-red series for a database the
        // app never configured.
        $container->register(BackupFreshnessCollector::class, BackupFreshnessCollector::class)
            ->setFactory([new Reference(BackupFreshnessCollectorFactory::class), 'create'])
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$clock', new Reference(ClockInterface::class))
            ->setArgument('$telemetry', new Reference(FrameworkTelemetry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->addTag('vortos.metrics_collector')
            ->setPublic(false);

        // Drill health, per RESTORE PATH. The freshness collector above answers "is there a recent
        // backup"; this answers "has it been proved restorable, and by which path". They are
        // genuinely different questions: a green logical drill says nothing about whether the WAL
        // chain replays, and once two drills run on two cadences an unlabelled "last drill" series
        // always reports the more frequent one.
        $container->register(DrillOutcomeCollectorFactory::class, DrillOutcomeCollectorFactory::class)
            ->setArgument('$loader', new Reference(\Vortos\Backup\Config\BackupConfigLoader::class))
            ->setPublic(false);

        $container->register(DrillOutcomeCollector::class, DrillOutcomeCollector::class)
            ->setFactory([new Reference(DrillOutcomeCollectorFactory::class), 'create'])
            ->setArgument('$reports', new Reference(DrillReportStoreInterface::class))
            ->setArgument('$catalog', new Reference(BackupCatalogReadModelInterface::class))
            ->setArgument('$clock', new Reference(ClockInterface::class))
            ->setArgument('$telemetry', new Reference(FrameworkTelemetry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->addTag('vortos.metrics_collector')
            ->setPublic(false);

        $container->register(\Vortos\Backup\Observability\RecoveryObjectivesCollector::class, \Vortos\Backup\Observability\RecoveryObjectivesCollector::class)
            ->setArgument('$inspector', new Reference(\Vortos\Backup\DR\RecoveryObjectivesInspector::class))
            ->setArgument('$telemetry', new Reference(FrameworkTelemetry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->addTag('vortos.metrics_collector')
            ->setPublic(false);
    }

}
