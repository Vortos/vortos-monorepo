# vortos/vortos-backup

Enterprise-grade database backups for the Vortos platform (Deploy/CI-CD Block 19).

`dump → store → verify → catalog → retain`, versioned and scheduled, behind the
OpsKit swappable-driver pattern. The reference stack backs up Postgres + Mongo to
Cloudflare R2 via the existing object store — but no provider name appears outside a
`Driver/` namespace.

## Concerns (two ports)

| Port | Drivers (in-core) | Selected by |
|------|-------------------|-------------|
| `Port\BackupTargetInterface` (dump source) | `postgres`, `mongo` | `#[AsDriver]` key |
| `Port\BackupStoreInterface` (destination)  | `object-store`       | `#[AsDriver]` key |

Both extend `OpsKit\DriverInterface`, so every driver reports a `CapabilityDescriptor`
validated at config time and asserted by the TCK (`Testing\*ConformanceTestCase`).

## Guarantees

- **Streamed, bounded memory.** Dumps flow process → store via multipart; the checksum
  is computed in the same pass (`Service\ChecksumStreamFilter`). No whole-artifact
  buffering; no plaintext dump on a tracked/persistent disk path.
- **Verified at creation.** `Service\IntegrityVerifier` reads the stored object back,
  re-checks the checksum (constant-time) and sniffs the format magic. A corrupt or
  truncated dump fails loudly and is never cataloged as good. A mid-stream subprocess
  failure is caught by `Service\Process\ProcessGuard` after the bytes are consumed.
- **Append-only catalog.** `Catalog\Dbal*` INSERTs once; a DB trigger rejects UPDATE
  (DELETE is permitted only for retention).
- **Safe retention.** `Domain\RetentionPolicy` is GFS with a hard `minKeepFloor` and a
  "never delete the most-recent" guard; dry-run is the default (`backup:retention`),
  `--apply` required to delete. WAL is pruned by the PITR invariant (kept iff ≥ the
  oldest retained base backup).
- **Full PITR.** `pg_basebackup` base backups + WAL shipping (`Pitr\PostgresWalArchiver`,
  idempotent). `Pitr\PitrPreflight` fails closed when the host isn't configured.

## Block boundaries

- **Block 17 (`vortos-alerts`)** — not required. Backup events broadcast on
  `Event\BackupEventSinkInterface` (logging default). A failed/integrity-failed backup
  is a `Critical` event; Block 17 registers an alerting sink via the
  `vortos.backup.event_sink` tag — zero changes here.
- **Block 20 (encryption/3-2-1/object-lock/drills)** — additive. At-rest envelope
  encryption slots into `Service\EncryptionSeam\StreamTransformInterface` (today an
  identity transform); immutability/cross-region are already declared store
  capabilities (honestly `false` for now).

## Host wiring (operator)

- **Schedule:** `backup:schedule` emits a managed cron fragment that invokes
  `backup:run`. The framework runs no scheduler.
- **PITR:** set `archive_mode=on`, `wal_level=replica`, and
  `archive_command = 'vortos backup:wal-archive %p --env=prod'` on the host. Verify
  with `Pitr\PitrPreflight`.

## Environment

| Var | Default | Purpose |
|-----|---------|---------|
| `VORTOS_BACKUP_STORE` | `object-store` | store driver key |
| `VORTOS_BACKUP_KEY_PREFIX` | `backups` | object key prefix |
| `VORTOS_BACKUP_LOCK_DIR` | `<project>/var/backup-locks` | single-flight locks |
| `VORTOS_BACKUP_MONGO_URI` | _(empty)_ | mongodump `--uri` |
| `VORTOS_BACKUP_DRILL_NETWORK` | _(empty)_ | network the drill containers join; give drills their own, joined only by the backup node, never the data network |
| `VORTOS_BACKUP_DRILL_MEMORY` | _(none)_ | memory ceiling per drill container (`3g`), swap included; must exceed the logical drill's 2 GiB data tmpfs by 256 MiB |
| `VORTOS_BACKUP_DRILL_CPUS` | _(none)_ | CPU ceiling per drill container (`1.0`) |

Every drill container also runs at a quarter of the default CPU weight, with a process limit of 1024 and an OOM
score of 500, so on a host shared with production the drill yields CPU and is killed first (`ContainerResources`).

## pgBackRest (physical backups and the WAL archive)

`config/backup.php` declares the repository and its schedules; the repository itself (bucket, cipher,
retention, compression) is pgBackRest's own configuration, baked into the database image.

```php
->pgBackRest(stanza: 'main', databaseService: 'write_db', repositoryEnvFile: '/opt/app/pgbackrest.env')
->schedule(fn ($s) => $s
    ->pgBackRestFull('0 2 * * 0')            // weekly full
    ->pgBackRestDifferential('0 2 * * 1-6')  // daily, changed blocks only
    ->pgBackRestVerify('30 4 * * 0')         // re-read the repository against its checksums
    ->pgBackRestDrill('30 1 * * *'))         // restore + replay to the end of the archive
```

- pgBackRest runs **inside the database container**; the backup node drives it with Docker exec through
  the least-privilege proxy (`VORTOS_BACKUP_DRILL_DOCKER_HOST`) and never holds the repository credential.
  Exec is detached and polled, so no proxy idle timeout can cut a long backup.
- Expiry is pgBackRest's own, run at the end of every backup — there is no retention schedule.
- The **drill** starts a disposable container from the database's own image, mounts the credential
  read-only, restores as the server user with `archive_mode=off` (a promoted drill never pushes a timeline
  into the production repository), waits for promotion, then runs the same invariants as every drill plus
  `wal_replayed`, which must reach the newest segment archived when the drill began.
- The **`pgbackrest-repository` probe** (Monitoring) pages when the repository is unreadable or not ok,
  when the newest backup or full is older than its schedule allows, or when the server reports segments
  archived that the repository never stored (`archive-push-queue-max` overflow).
- **The archive queue is watched before it overflows.** Declare pgBackRest's own limit,
  `->pgBackRest(..., archivePushQueueMaxBytes: 2 * 1024 ** 3)`, and every worker tick compares the WAL
  waiting to be archived with it: `backup.archive_queue_filling` at 50 % and 75 % (warning) and 90 %
  (critical), once per level on the way up. If the queue is dropped anyway, `backup.archive_gap` pages and a
  full backup of every repository is owed; the worker takes it, through that repository's full schedule, as
  soon as archiving works again, and the debt survives a restart (it lives in the schedule state store).
- The recovery-time projection anchors on the newest pgBackRest backup when pgBackRest is declared.
- **Verify is judged on what it checked, never its exit code.** `pgbackrest verify` exits 0 whatever it
  finds; a repository it cannot read at all is `status: error` on stdout. The framework runs it with
  `--output=text --verbose` and passes only on `status: ok` with at least one backup valid and every WAL
  file it checked valid. `->pgBackRestVerify(..., scope: PgBackRestVerifyScope::NewestBackup)` verifies the
  newest backup set and the WAL that makes it consistent (`--set`), about one full backup's worth of reads —
  the choice for a copy whose provider meters or caps downloads.
- Operator: `backup:pgbackrest status|info|check|backup --type=full|diff|verify [--set=<label>|newest]|drill`.
- **Cutover.** Remove the framework `physical_base` backup and drill from the schedule, ship the image with
  pgBackRest as the only `archive_command`, then `backup:pitr:retire` (dry run) and `--apply`: it deletes
  every framework base backup and WAL segment, store and catalog, and refuses while either is still
  scheduled, while the repository is not healthy, or when the newest point-in-time drill did not restore.
  Logical dumps are untouched. The `wal-efficiency` probe passes as not-in-use once no base is scheduled.

### Off-site immutable copy

Encryption protects a leaked bucket, not a compromised server: the server holds a key that writes, and
expiry needs it to delete. A second pgBackRest repository at another provider, on a **versioned bucket with
a COMPLIANCE-mode Object Lock**, is the copy that key cannot destroy — its deletes only hide, the locked
versions stay, and pgBackRest's `--repo-target-time` reads the repository as it stood before.

```php
->pgBackRest(stanza: 'main', databaseService: 'write_db', repositoryEnvFile: '/opt/app/pgbackrest.env',
    offsite: new PgBackRestOffsite(repo: 2, bucket: 'acme-pgbackrest-offsite',
        endpoint: 'https://s3.us-west-004.backblazeb2.com', region: 'us-west-004', minimumLockDays: 21))
->schedule(fn ($s) => $s
    // ... primary schedules as above ...
    ->pgBackRestFull('0 3 * * 0', name: 'pgbackrest-offsite-full', offsite: true)
    ->pgBackRestDifferential('0 3 * * 1-6', name: 'pgbackrest-offsite-diff', offsite: true)
    ->pgBackRestVerify('0 4 * * 3', name: 'pgbackrest-offsite-verify', offsite: true, scope: PgBackRestVerifyScope::NewestBackup)
    ->pgBackRestDrill('0 5 * * 0', name: 'pgbackrest-offsite-drill', offsite: true))
```

- Backups are per repository, so the copy has its own schedules. A full and a drill are required at load.
- **Feed it WAL by copy, not from the archive_command** (`walCopyConfig` + `primaryArchiveConfig`). archive-push
  reports a segment archived only once every repository it knows has it, so an outage at the off-site provider
  stalls archiving to the primary too, and at `archive-push-queue-max` pgBackRest drops the WAL from both. Give
  the server an archive config naming the primary alone, and a second config naming the copy alone (under its
  own index, so its key env vars apply); run `vortos:backup:pgbackrest-wal-copy` beside the backup worker (never
  inside it: an off-site backup waits for its last segment to be copied). It copies every segment newer than the
  copy's newest, oldest first, timeline histories before segments; a failure stops at that segment and the next
  tick retries, so nothing is skipped. `backup.offsite_wal_lagging` fires after an hour behind (warning) and a
  day (critical); the probe allows 60 segments of lag. `check` uses the primary-only config; off-site backups
  wait up to 10 minutes for their last segment.

  ```php
  offsite: new PgBackRestOffsite(repo: 2, /* ... */, walCopyConfig: '/etc/pgbackrest/offsite-copy.conf',
      primaryArchiveConfig: '/etc/pgbackrest/archive-primary.conf'),
  // postgresql.conf: archive_command = 'pgbackrest --config=/etc/pgbackrest/archive-primary.conf --stanza=main archive-push %p'
  // the database image must create the copy spool (default /var/spool/pgbackrest/offsite-copy).
  ```
- With a copy declared, every command names its repository (`--repo=N`): unnamed, `info` merges both and a
  healthy primary would hide a stale copy.
- The **`pgbackrest-offsite-repository` probe** judges the copy on its own schedules and archive, and reads
  the bucket's lock back from the provider with a read-only key (`VORTOS_BACKUP_OFFSITE_AUDIT_ACCESS_KEY_ID`
  / `_SECRET_ACCESS_KEY` on the backup node): versioning on, default retention COMPLIANCE, at least
  `minimumLockDays`. GOVERNANCE fails — a key with the bypass permission removes it.
- `minimumLockDays` must outlast the oldest backup a restore inside the retention window needs: retention
  plus one full cycle.
- Operator: `backup:pgbackrest status|info|backup|verify|drill --repository=offsite`.
