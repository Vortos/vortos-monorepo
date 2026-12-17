<?php

declare(strict_types=1);

namespace Vortos\Backup\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Vortos\Backup\Config\BackupConfigLoader;
use Vortos\Backup\PgBackRest\PgBackRestBackupType;
use Vortos\Backup\PgBackRest\PgBackRestClient;
use Vortos\Backup\PgBackRest\PgBackRestDrill;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryInspector;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryStatus;

/**
 * Drives pgBackRest by hand, the same way the backup worker does: inside the database container
 * through the Docker API proxy. `status` is the repository probe's own assessment.
 *
 * Output is written, not logged: production hides info-level logs, and an operator must see the result.
 * Exit code 0 only when the action succeeded (for `status`: the repository is healthy).
 */
#[AsCommand(name: 'backup:pgbackrest', description: 'pgBackRest: status | info | check | backup --type=full|diff | verify | drill')]
final class BackupPgBackRestCommand extends Command
{
    public function __construct(
        private readonly ?PgBackRestClient $client,
        private readonly ?PgBackRestDrill $drill,
        private readonly PgBackRestRepositoryInspector $inspector,
        private readonly BackupConfigLoader $loader,
        private readonly ?PgBackRestRepositoryInspector $offsiteInspector = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'status, info, check, backup, verify or drill');
        $this->addOption('type', null, InputOption::VALUE_REQUIRED, 'backup type: full or diff', 'diff');
        $this->addOption('repository', null, InputOption::VALUE_REQUIRED, 'primary or offsite (status, info, backup, verify, drill)', 'primary');
        $this->addOption('set', null, InputOption::VALUE_REQUIRED, 'verify: one backup label, or "newest"; omitted, the whole repository');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');

        if ($this->client === null || $this->drill === null) {
            $output->writeln('<error>pgBackRest is not wired here: it needs ->pgBackRest(...) in config/backup.php and the Docker API proxy (VORTOS_BACKUP_DRILL_DOCKER_HOST).</error>');

            return 2;
        }

        try {
            $role = PgBackRestRepositoryRole::tryFrom((string) $input->getOption('repository'))
                ?? throw new \InvalidArgumentException('--repository must be primary or offsite.');

            return match ($action) {
                'status' => $this->status($output, $role),
                'info' => $this->info($output, $role),
                'check' => $this->done($output, 'check passed: the server archives into the stanza, in every repository', fn () => $this->client->check()),
                'backup' => $this->backup($input, $output, $role),
                'verify' => $this->verify($input, $output, $role),
                'drill' => $this->runDrill($output, $role),
                default => throw new \InvalidArgumentException(sprintf('Unknown action "%s".', $action)),
            };
        } catch (Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
    }

    private function status(OutputInterface $output, PgBackRestRepositoryRole $role): int
    {
        $inspector = $role === PgBackRestRepositoryRole::Offsite
            ? ($this->offsiteInspector ?? throw new \InvalidArgumentException('No off-site inspector is wired here.'))
            : $this->inspector;
        $assessment = $inspector->assess();
        $output->writeln((string) json_encode($assessment->toDetail(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $assessment->status === PgBackRestRepositoryStatus::Healthy ? Command::SUCCESS : Command::FAILURE;
    }

    private function info(OutputInterface $output, PgBackRestRepositoryRole $role): int
    {
        \assert($this->client !== null);
        $info = $this->client->info($role);
        $output->writeln(sprintf('[%s] stanza %s: %s (code %d), cipher %s, archive %s .. %s', $role->value, $info->stanza, $info->statusMessage, $info->statusCode, $info->cipher ?? 'none', $info->archiveMin ?? '-', $info->archiveMax ?? '-'));
        foreach ($info->backups as $backup) {
            $output->writeln(sprintf(
                '  %-4s %s  %s  %d MiB data, %d MiB added%s',
                $backup->type->value,
                $backup->label,
                $backup->stoppedAt->format('Y-m-d H:i:s'),
                intdiv($backup->databaseBytes, 1 << 20),
                intdiv($backup->repositoryDeltaBytes, 1 << 20),
                $backup->error ? '  CHECKSUM ERROR' : '',
            ));
        }

        return $info->isOk() ? Command::SUCCESS : Command::FAILURE;
    }

    private function backup(InputInterface $input, OutputInterface $output, PgBackRestRepositoryRole $role): int
    {
        \assert($this->client !== null);
        $type = PgBackRestBackupType::tryFrom((string) $input->getOption('type'));
        if ($type === null || $type === PgBackRestBackupType::Incremental) {
            throw new \InvalidArgumentException('--type must be full or diff.');
        }

        $this->client->backup($type, $role);

        return $this->info($output, $role);
    }

    private function verify(InputInterface $input, OutputInterface $output, PgBackRestRepositoryRole $role): int
    {
        \assert($this->client !== null);
        $set = $input->getOption('set');
        $set = \is_string($set) && $set !== '' ? $set : null;
        if ($set === 'newest') {
            $set = $this->client->info($role)->newest()->label
                ?? throw new \RuntimeException(sprintf('the %s repository lists no backup to verify.', $role->value));
        }

        $report = $this->client->verify($role, $set);
        $output->writeln(sprintf(
            'verify passed: %s of the %s repository match their checksums (%d backup files, %d WAL files; valid backups: %s)',
            $set !== null ? 'backup ' . $set . ' and the WAL it needs' : 'every backup and WAL file',
            $role->value,
            $report->filesChecked(),
            $report->walChecked(),
            implode(', ', $report->validBackups()),
        ));

        return Command::SUCCESS;
    }

    private function runDrill(OutputInterface $output, PgBackRestRepositoryRole $role): int
    {
        \assert($this->drill !== null);
        $report = $this->drill->run($this->loader->environment(), $role);
        $output->writeln((string) json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $report->restored() ? Command::SUCCESS : Command::FAILURE;
    }

    private function done(OutputInterface $output, string $message, callable $action): int
    {
        $action();
        $output->writeln($message);

        return Command::SUCCESS;
    }
}
