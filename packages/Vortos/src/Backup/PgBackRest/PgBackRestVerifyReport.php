<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

/**
 * What `pgbackrest verify --output=text --verbose` says it checked, and whether that is a pass.
 *
 * WHY THE EXIT CODE IS NOT ENOUGH. pgBackRest's verify reports its findings in its output and exits 0
 * whatever it found (2.59 command/verify/verify.c, cmdVerify: the result is logged, never thrown). A
 * repository it could not read at all — "No usable backup.info file", every object refused with a 403 —
 * is `status: error` on stdout and exit code 0. Judged by its exit code, a verify cannot fail: on
 * 2026-12-17 one reported an off-site repository "verified against its checksums" while the provider
 * refused every read.
 *
 * So a pass needs positive evidence, and anything short of it is a failure:
 *  - the overall `status: ok` line (only printed with --verbose when nothing failed);
 *  - at least one backup listed `valid` with every file it checked valid — an `ok` with
 *    "backup: none found" verified nothing;
 *  - every archive id listed with as many valid WAL files as it checked.
 */
final readonly class PgBackRestVerifyReport
{
    /**
     * @param array<string, array{status: string, checked: int, valid: int}> $backups by label
     * @param array<string, array{checked: int, valid: int}>                  $archives by archive id
     */
    private function __construct(
        public ?string $status,
        public array $backups,
        public array $archives,
        private string $output,
    ) {}

    public static function fromOutput(string $output): self
    {
        $status = null;
        if (preg_match('/^status: (\S+)\s*$/m', $output, $m) === 1) {
            $status = $m[1];
        }

        $backups = [];
        preg_match_all('/^\s*backup: (\S+), status: ([a-z -]+), total files checked: (\d+), total valid files: (\d+)\s*$/m', $output, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            $backups[$row[1]] = ['status' => trim($row[2]), 'checked' => (int) $row[3], 'valid' => (int) $row[4]];
        }

        $archives = [];
        preg_match_all('/^\s*archiveId: (\S+), total WAL checked: (\d+), total valid WAL: (\d+)\s*$/m', $output, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            $archives[$row[1]] = ['checked' => (int) $row[2], 'valid' => (int) $row[3]];
        }

        return new self($status, $backups, $archives, $output);
    }

    /**
     * Why this report is not a pass, or null when it is.
     *
     * @param string|null $expectedBackup the label a `--set` verify was asked for; it must be among the valid
     */
    public function failure(?string $expectedBackup = null): ?string
    {
        if ($this->status === null) {
            return 'pgbackrest verify printed no status line, so nothing it checked can be trusted: ' . $this->tail();
        }
        if ($this->status !== 'ok') {
            return sprintf('pgbackrest verify reported status "%s": %s', $this->status, $this->tail());
        }

        $valid = $this->validBackups();
        if ($valid === []) {
            return 'pgbackrest verify found no backup to check (status ok, but nothing was verified): ' . $this->tail();
        }
        foreach ($this->backups as $label => $backup) {
            if ($backup['status'] !== 'valid' && $backup['status'] !== 'in-progress') {
                return sprintf('pgbackrest verify lists backup %s as "%s"', $label, $backup['status']);
            }
        }
        if ($expectedBackup !== null && !\in_array($expectedBackup, $valid, true)) {
            return sprintf('pgbackrest verify was asked for backup %s but did not list it as valid: %s', $expectedBackup, $this->tail());
        }
        if ($this->archives === []) {
            return 'pgbackrest verify checked no WAL, so the backup cannot be shown to be consistent: ' . $this->tail();
        }
        foreach ($this->archives as $id => $archive) {
            if ($archive['checked'] === 0 || $archive['valid'] !== $archive['checked']) {
                return sprintf('pgbackrest verify found %d of %d WAL files valid in archive %s', $archive['valid'], $archive['checked'], $id);
            }
        }

        return null;
    }

    /** @return list<string> labels of the backups verified valid */
    public function validBackups(): array
    {
        $valid = [];
        foreach ($this->backups as $label => $backup) {
            if ($backup['status'] === 'valid' && $backup['checked'] > 0 && $backup['valid'] === $backup['checked']) {
                $valid[] = $label;
            }
        }

        return $valid;
    }

    public function filesChecked(): int
    {
        return array_sum(array_column($this->backups, 'checked'));
    }

    public function walChecked(): int
    {
        return array_sum(array_column($this->archives, 'checked'));
    }

    private function tail(): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $this->output)), static fn (string $l): bool => $l !== ''));

        return $lines === [] ? '(no output)' : implode(' | ', \array_slice($lines, -12));
    }
}
