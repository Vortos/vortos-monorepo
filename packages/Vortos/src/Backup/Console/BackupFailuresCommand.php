<?php

declare(strict_types=1);

namespace Vortos\Backup\Console;

use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Vortos\Backup\Runtime\BackupRunFailureLogInterface;

/**
 * Why scheduled backup runs failed, newest first, from the database — for after the logs have gone.
 * Output is written, not logged: production hides info-level logs, and an operator must see it.
 */
#[AsCommand(name: 'backup:failures', description: 'List recent failed backup-lifecycle attempts and why they failed')]
final class BackupFailuresCommand extends Command
{
    public function __construct(private readonly BackupRunFailureLogInterface $failures)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'how many to show', '20');
        $this->addOption('since', null, InputOption::VALUE_REQUIRED, 'only failures at or after this time (e.g. 2026-12-17 or "-7 days")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $since = $input->getOption('since');
        $rows = $this->failures->recent(
            max(1, (int) $input->getOption('limit')),
            \is_string($since) && $since !== '' ? new DateTimeImmutable($since) : null,
        );

        if ($rows === []) {
            $output->writeln('No failed backup runs recorded in the retention window.');

            return Command::SUCCESS;
        }

        foreach ($rows as $f) {
            $output->writeln(sprintf(
                '%s  %s (%s, %s) occurrence %s, attempt %d%s',
                $f->failedAt->format('Y-m-d H:i:s'),
                $f->schedule,
                $f->type,
                $f->repository,
                $f->occurrence?->format('Y-m-d H:i') ?? 'unknown',
                $f->attempt,
                $f->gaveUp ? ', GAVE UP' : '',
            ));
            $output->writeln('    ' . $f->error);
        }

        return Command::SUCCESS;
    }
}
