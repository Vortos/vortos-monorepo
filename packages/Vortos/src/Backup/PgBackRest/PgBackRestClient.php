<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

/**
 * The pgBackRest operations the framework drives. Every one fails loudly: a non-zero exit is an
 * exception carrying pgBackRest's own (already redacted) explanation, never a logged warning.
 */
final class PgBackRestClient
{
    private const SHORT_TIMEOUT_SECONDS = 300;
    /** How long an off-site backup waits for its last segment to be copied in (copier ticks are 30 s). */
    public const COPIED_WAL_ARCHIVE_TIMEOUT_SECONDS = 600;
    /** One segment fetched or pushed; WAL segments are at most 1 GiB and usually 16 MiB or less. */
    private const SEGMENT_TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly PgBackRestExecutorInterface $executor,
        private readonly PgBackRestRepository $repository,
    ) {}

    public function repository(): PgBackRestRepository
    {
        return $this->repository;
    }

    public function info(PgBackRestRepositoryRole $role = PgBackRestRepositoryRole::Primary): PgBackRestInfo
    {
        $arguments = ['info', ...$this->repository->repoArgument($role), '--output=json'];
        $result = $this->executor->run($arguments, self::SHORT_TIMEOUT_SECONDS);

        if (!$result->succeeded()) {
            throw PgBackRestCommandFailedException::for($arguments, $result);
        }

        return PgBackRestInfo::fromJson($result->stdout, $this->repository->stanza);
    }

    /**
     * Take a backup. pgBackRest expires what its retention no longer needs as the last step of every
     * backup, so there is no separate retention schedule to forget.
     */
    public function backup(PgBackRestBackupType $type, PgBackRestRepositoryRole $role = PgBackRestRepositoryRole::Primary): void
    {
        // A backup waits for the WAL that makes it consistent to reach its repository (archive-check). The
        // off-site one gets that WAL from the copier, a tick or two later than the server archives it.
        $timeout = $role === PgBackRestRepositoryRole::Offsite && $this->repository->offsite?->isWalCopied() === true
            ? ['--archive-timeout=' . self::COPIED_WAL_ARCHIVE_TIMEOUT_SECONDS]
            : [];
        $this->run(['backup', ...$this->repository->repoArgument($role), '--type=' . $type->value, ...$timeout], $this->repository->commandTimeoutSeconds);
    }

    /**
     * Re-read the repository (or one backup set of it) and check every file against the checksum recorded
     * when it was written. Judged on what pgBackRest says it checked, never on its exit code, which is 0
     * whatever verify found ({@see PgBackRestVerifyReport}): throws unless the report is a pass.
     *
     * @param string|null $set one backup label: that backup, what it references and the WAL that makes it consistent
     */
    public function verify(PgBackRestRepositoryRole $role = PgBackRestRepositoryRole::Primary, ?string $set = null): PgBackRestVerifyReport
    {
        if ($set !== null && preg_match('/^\d{8}-\d{6}F(_\d{8}-\d{6}[DI])?$/', $set) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a pgBackRest backup label.', $set));
        }

        $arguments = ['verify', ...$this->repository->repoArgument($role), ...($set !== null ? ['--set=' . $set] : []), '--output=text', '--verbose'];
        $result = $this->executor->run($arguments, $this->repository->commandTimeoutSeconds);

        if (!$result->succeeded()) {
            throw PgBackRestCommandFailedException::for($arguments, $result);
        }

        $report = PgBackRestVerifyReport::fromOutput($result->stdout);
        $failure = $report->failure($set);
        if ($failure !== null) {
            throw new PgBackRestCommandFailedException(sprintf('pgbackrest %s exited 0 but did not pass: %s', implode(' ', $arguments), $failure));
        }

        return $report;
    }

    /**
     * Prove the server archives into this stanza: forces a WAL switch and waits for that segment. In every
     * repository its archive_command reaches; with the off-site copy fed by the copier, that is the primary,
     * checked with the archive_command's own config (check has no --repo).
     */
    public function check(): void
    {
        $offsite = $this->repository->offsite;
        $this->run(
            [...($offsite?->primaryArchiveConfig !== null ? ['--config=' . $offsite->primaryArchiveConfig] : []), 'check'],
            self::SHORT_TIMEOUT_SECONDS,
        );
    }

    /**
     * What one directory of a repository holds: name => type ('file', 'path', 'link'). Relative to the
     * repository root, e.g. `archive/<stanza>/18-1`.
     *
     * @return array<string, string>
     */
    public function list(PgBackRestRepositoryRole $role, string $path): array
    {
        if (preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path) !== 1 || str_contains($path, '..')) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a repository path.', $path));
        }
        $arguments = ['repo-ls', ...$this->repository->repoArgument($role), '--output=json', $path];
        $result = $this->executor->run($arguments, self::SHORT_TIMEOUT_SECONDS);
        if (!$result->succeeded()) {
            throw PgBackRestCommandFailedException::for($arguments, $result);
        }

        $decoded = json_decode($result->stdout, true);
        if (!\is_array($decoded)) {
            throw new PgBackRestCommandFailedException(sprintf('pgbackrest repo-ls %s did not return JSON.', $path));
        }
        $entries = [];
        foreach ($decoded as $name => $entry) {
            if ($name !== '.' && \is_array($entry) && \is_string($entry['type'] ?? null)) {
                $entries[(string) $name] = $entry['type'];
            }
        }

        return $entries;
    }

    /**
     * Copy one archived file (a WAL segment or a timeline history) from the primary into the off-site
     * repository: fetched into the copy spool, pushed with the off-site-only config, then removed. Pushing a
     * file the repository already holds with the same checksum succeeds, so a retry is harmless.
     */
    public function copyArchivedToOffsite(string $file): void
    {
        $offsite = $this->repository->offsite;
        if ($offsite === null || $offsite->walCopyConfig === null) {
            throw new \LogicException('No off-site WAL copy is declared (PgBackRestOffsite walCopyConfig).');
        }
        if (preg_match('/^([0-9A-F]{24}|[0-9A-F]{8}\.history)$/', $file) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a WAL segment or timeline history name.', $file));
        }

        $spooled = rtrim($offsite->walCopySpoolPath, '/') . '/' . $file;
        try {
            // Synchronous: the server's async queue and prefetch belong to the server, not to this copy.
            $this->run(['--no-archive-async', '--repo=1', 'archive-get', $file, $spooled], self::SEGMENT_TIMEOUT_SECONDS);
            $this->run(['--config=' . $offsite->walCopyConfig, '--no-archive-async', 'archive-push', $spooled], self::SEGMENT_TIMEOUT_SECONDS);
        } finally {
            $this->executor->removeFile($spooled, self::SHORT_TIMEOUT_SECONDS);
        }
    }

    public function databaseImage(): string
    {
        return $this->executor->databaseImage();
    }

    /**
     * @param list<string> $arguments
     */
    private function run(array $arguments, int $timeoutSeconds): void
    {
        $result = $this->executor->run($arguments, $timeoutSeconds);

        if (!$result->succeeded()) {
            throw PgBackRestCommandFailedException::for($arguments, $result);
        }
    }
}
