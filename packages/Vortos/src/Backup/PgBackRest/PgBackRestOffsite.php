<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

use InvalidArgumentException;

/**
 * pgBackRest's off-site repository: a second copy at another provider that a compromise of the server
 * cannot destroy (config/backup.php ->pgBackRest(offsite: ...)).
 *
 * WHY THIS SHAPE. Encryption protects a leaked bucket, not a compromised server: the server must hold a
 * key that writes, and pgBackRest's expiry needs that key to delete. A key that can delete can wipe a
 * repository. What it cannot do is remove an object version still under a COMPLIANCE-mode Object Lock
 * on a versioned bucket — not with that key, not with the account's master key. Its deletes only hide;
 * the versions stay, and pgBackRest's own `--repo-target-time` reads the repository as it was before.
 * That is the documented recovery for "deleted or corrupted by user accident or malware" (pgBackRest
 * help, repo-target-time), and the industry's immutable-copy control (3-2-1-1: one copy immutable).
 *
 * Only what the framework must check is declared here: the repository's index, and where its lock can
 * be read back. Bucket, endpoint, retention and cipher are pgBackRest's own configuration, as for the
 * primary; the application's contract test holds the two in step.
 *
 * WAL REACHES IT BY COPY, NOT LIVE ({@see $walCopyConfig}). pgBackRest's archive-push sends every segment to
 * every repository and tells PostgreSQL "archived" only when all of them have it. With the off-site copy in
 * the archive_command, an outage at its provider (2026-12-17: Backblaze's daily cap) stalls archiving for
 * the primary too; WAL queues, and at archive-push-queue-max pgBackRest DROPS it, from both repositories
 * (measured: the dropped segments never reached repo1). So the server archives to the primary alone, and
 * {@see PgBackRestWalCopier} copies each segment from the primary into this repository with a config file
 * that names only it. An outage here then delays the off-site copy and nothing else.
 *
 * {@see $minimumLockDays} is the shortest default retention the bucket may carry. It must outlast the
 * oldest backup a restore inside the retention window needs — retention plus one full-backup cycle — or
 * an attacker can still destroy the start of the chain.
 */
final readonly class PgBackRestOffsite
{
    public function __construct(
        /** pgBackRest's index for this repository (repo2-*). */
        public int $repo,
        public string $bucket,
        /** S3 endpoint URL, e.g. https://s3.us-west-004.backblazeb2.com */
        public string $endpoint,
        public string $region,
        public int $minimumLockDays,
        /**
         * Env prefix of the read-only key the health probe audits the lock with: <prefix>_ACCESS_KEY_ID and
         * <prefix>_SECRET_ACCESS_KEY. It reads bucket settings only, never objects; the write key stays
         * in the database container.
         */
        public string $auditCredentialEnvPrefix = 'VORTOS_BACKUP_OFFSITE_AUDIT',
        /**
         * Absolute path, inside the database container, of a pgBackRest config file that declares this
         * repository alone (under its own index, so its key env vars apply). Set when the server's
         * archive_command pushes to the primary only; the WAL copier then pushes here with this file.
         * Null: the archive_command pushes to both repositories itself (not recommended, see above).
         */
        public ?string $walCopyConfig = null,
        /**
         * The config file the server's archive_command uses, declaring the primary alone. Required with
         * {@see $walCopyConfig}: `pgbackrest check` (which has no --repo) runs with it, so it proves what the
         * server really does instead of waiting for a segment the copier has not copied yet.
         */
        public ?string $primaryArchiveConfig = null,
        /** Where, inside the database container, the copier puts one segment between fetching and pushing it. */
        public string $walCopySpoolPath = '/var/spool/pgbackrest/offsite-copy',
    ) {
        if ($repo < 2 || $repo > 256) {
            throw new InvalidArgumentException(sprintf('The off-site pgBackRest repository index must be 2-256 (repo1 is the primary), got %d.', $repo));
        }
        if (preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket) !== 1) {
            throw new InvalidArgumentException(sprintf('Off-site bucket must be a bucket name, got "%s".', $bucket));
        }
        if (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#', $endpoint) !== 1) {
            throw new InvalidArgumentException(sprintf('Off-site endpoint must be an https:// host URL, got "%s".', $endpoint));
        }
        if (preg_match('/^[a-z0-9-]+$/', $region) !== 1) {
            throw new InvalidArgumentException(sprintf('Off-site region must be a region name, got "%s".', $region));
        }
        if ($minimumLockDays < 1) {
            throw new InvalidArgumentException('The off-site repository needs a lock of at least one day; without one it protects nothing.');
        }
        if (($walCopyConfig === null) !== ($primaryArchiveConfig === null)) {
            throw new InvalidArgumentException('Off-site WAL copying needs both walCopyConfig (this repository alone) and primaryArchiveConfig (the archive_command\'s, the primary alone).');
        }
        if ($primaryArchiveConfig !== null && (preg_match('#^/[A-Za-z0-9_./-]+\.conf$#', $primaryArchiveConfig) !== 1 || str_contains($primaryArchiveConfig, '..'))) {
            throw new InvalidArgumentException(sprintf('Primary archive config must be an absolute path to a .conf file, got "%s".', $primaryArchiveConfig));
        }
        if ($walCopyConfig !== null && (preg_match('#^/[A-Za-z0-9_./-]+\.conf$#', $walCopyConfig) !== 1 || str_contains($walCopyConfig, '..'))) {
            throw new InvalidArgumentException(sprintf('Off-site WAL copy config must be an absolute path to a .conf file, got "%s".', $walCopyConfig));
        }
        if (preg_match('#^/[A-Za-z0-9_./-]+$#', $walCopySpoolPath) !== 1 || str_contains($walCopySpoolPath, '..') || rtrim($walCopySpoolPath, '/') === '') {
            throw new InvalidArgumentException(sprintf('Off-site WAL copy spool must be an absolute directory path, got "%s".', $walCopySpoolPath));
        }
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $auditCredentialEnvPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Audit credential env prefix must be an env name prefix, got "%s".', $auditCredentialEnvPrefix));
        }
    }

    /** Whether WAL reaches this repository through the copier rather than the server's archive_command. */
    public function isWalCopied(): bool
    {
        return $this->walCopyConfig !== null;
    }
}
