<?php

declare(strict_types=1);

namespace Vortos\Alerts\Console;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Vortos\Alerts\Integration\Health\HealthProbeAlertSource;

/**
 * Judges the health-probe alert rules that belong to THIS node (VORTOS_ALERTS_NODE), for a node that runs no
 * scheduler consumer of its own.
 *
 * The scheduled evaluation runs wherever the scheduler's commands are consumed: the application worker. A probe that
 * only another node can answer (pgBackRest's repository and the cluster's configuration, read through the backup
 * node's Docker API proxy) reads "not watched here" on the worker, a Warn, so its rule could never fire: the backup
 * repository, its off-site copy, configuration drift and the recovery-time projection went unalerted while their
 * owner reported them failing (pentest 2026-12-18). Those rules carry `node: <owner>` and the owner runs this loop.
 *
 * Stale alerts are closed by the scheduled evaluation's resolver; this loop only refreshes what it judges. If it
 * stops, the supervisor event listener reports the exit.
 */
#[AsCommand(
    name: 'vortos:alerts:evaluate-probes',
    description: "Evaluate the health-probe alert rules owned by this node (VORTOS_ALERTS_NODE)",
)]
final class EvaluateProbesCommand extends Command
{
    private bool $shouldStop = false;

    public function __construct(
        private readonly ?HealthProbeAlertSource $source,
        private readonly ClockInterface $clock,
        private readonly string $env,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('loop', null, InputOption::VALUE_NONE, 'Run continuously as a supervised worker')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Seconds between evaluations in --loop mode', '60');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $source = $this->source;
        if ($source === null) {
            // Exit non-zero so a supervised loop goes FATAL and the supervisor event listener reports it.
            $output->writeln('<error>No health-probe alert source: vortos-health is not registered in this container.</error>');

            return Command::FAILURE;
        }

        if (!$input->getOption('loop')) {
            $output->writeln(sprintf('Evaluated: %d alert event(s) dispatched.', count($source->tick($this->env, $this->clock->now()))));

            return Command::SUCCESS;
        }

        $interval = max(10, (int) $input->getOption('interval'));
        $this->installSignalHandlers();
        $output->writeln(sprintf('<info>vortos:alerts:evaluate-probes started</info>, interval=%ds', $interval));

        while (!$this->shouldStop) {
            try {
                $source->tick($this->env, $this->clock->now());
            } catch (Throwable $e) {
                // One failed round must not end the loop: the next minute may well succeed, and a dead
                // evaluator is exactly the silence this command exists to remove.
                $output->writeln(sprintf('<error>evaluation failed: %s</error>', $e->getMessage()));
            }

            $this->interruptibleSleep($interval);
        }

        return Command::SUCCESS;
    }

    /** Sleep in 1s slices so SIGTERM is honoured within a second rather than after a full interval. */
    private function interruptibleSleep(int $seconds): void
    {
        for ($i = 0; $i < $seconds && !$this->shouldStop; $i++) {
            sleep(1);
        }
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
}
