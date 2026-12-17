<?php

declare(strict_types=1);

namespace Vortos\Backup\Console;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Vortos\Backup\PgBackRest\PgBackRestWalCopier;

/**
 * The long-running process that copies archived WAL from the primary pgBackRest repository into the off-site one
 * ({@see PgBackRestWalCopier}). Its own process, beside the backup worker: an off-site backup waits for its last
 * segment to be copied, and the worker is busy running that backup.
 *
 * Where no off-site copy is fed by copy, it says so and idles until stopped, so a process manager that restarts
 * on any exit does not spin it.
 */
#[AsCommand(name: 'vortos:backup:pgbackrest-wal-copy', description: 'Copy archived WAL from the primary pgBackRest repository into the off-site one.')]
final class BackupPgBackRestWalCopyCommand extends Command
{
    private bool $shouldStop = false;

    public function __construct(
        private readonly ?PgBackRestWalCopier $copier,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Seconds between copies', '30');
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Copy what is waiting once and exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $once = (bool) $input->getOption('once');
        $interval = max(5, (int) $input->getOption('interval'));
        $this->installSignalHandlers();

        if ($this->copier === null) {
            $output->writeln('<comment>No off-site pgBackRest repository is fed by copy (PgBackRestOffsite walCopyConfig): nothing to copy.</comment>');
            while (!$once && !$this->shouldStop) {
                $this->interruptibleSleep(3600);
            }

            return Command::SUCCESS;
        }

        $output->writeln(sprintf('<info>vortos:backup:pgbackrest-wal-copy started</info>, every %ds%s', $interval, $once ? ' (once)' : ''));
        $ok = true;
        do {
            $result = $this->copier->tick($this->clock->now());
            $ok = $result->succeeded();
            // Quiet when there was nothing to do; every copy and every failure is a line.
            if ($result->copied > 0 || !$ok) {
                $output->writeln(sprintf(
                    '%d copied, %s waiting%s',
                    $result->copied,
                    $result->pending === null ? 'unknown' : (string) $result->pending,
                    $ok ? '' : ': ' . $result->error,
                ));
            }
            if ($once || $this->shouldStop) {
                break;
            }
            // A full batch means more is waiting: go again at once.
            if ($ok && $result->copied >= PgBackRestWalCopier::BATCH) {
                continue;
            }
            $this->interruptibleSleep($interval);
        } while (!$this->shouldStop);

        return $once && !$ok ? Command::FAILURE : Command::SUCCESS;
    }

    private function installSignalHandlers(): void
    {
        if (!\function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->shouldStop = true;
        };
        pcntl_signal(\SIGTERM, $stop);
        pcntl_signal(\SIGINT, $stop);
    }

    private function interruptibleSleep(int $seconds): void
    {
        for ($i = 0; $i < $seconds && !$this->shouldStop; $i++) {
            sleep(1);
        }
    }
}
