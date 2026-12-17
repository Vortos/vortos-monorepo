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
        $this->run(['backup', ...$this->repository->repoArgument($role), '--type=' . $type->value], $this->repository->commandTimeoutSeconds);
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

    /** Prove the server archives into this stanza, in every repository: forces a WAL switch and waits for that segment. */
    public function check(): void
    {
        $this->run(['check'], self::SHORT_TIMEOUT_SECONDS);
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
