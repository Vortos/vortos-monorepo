<?php

declare(strict_types=1);

namespace Vortos\Messaging\Driver\Kafka\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Vortos\Messaging\Driver\Kafka\Provisioning\KafkaTopicListerInterface;
use Vortos\Messaging\Driver\Kafka\Provisioning\KafkaTopicManifest;
use Vortos\Messaging\Registry\ConsumerRegistry;
use Vortos\Messaging\Registry\TransportRegistry;

/**
 * The Kafka topics the application declares ({@see KafkaTopicManifest}).
 *
 *   vortos:kafka:topics                        list them
 *   vortos:kafka:topics --write=<file>         write the manifest the broker's provisioning reads
 *   vortos:kafka:topics --diff=<file>          exit 1 when that manifest is not what the code declares (CI)
 *   vortos:kafka:topics --check [--wait=<s>]   exit 1 while any declared topic is missing from the broker (deploy,
 *                                               before cutover: a release must not take traffic it cannot carry)
 */
#[AsCommand(name: 'vortos:kafka:topics', description: 'List, write, diff or check the Kafka topics the application declares.')]
final class KafkaTopicsCommand extends Command
{
    public function __construct(
        private readonly TransportRegistry $transports,
        private readonly ConsumerRegistry $consumers,
        private readonly KafkaTopicListerInterface $lister,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('write', null, InputOption::VALUE_REQUIRED, 'Write the manifest to this file');
        $this->addOption('diff', null, InputOption::VALUE_REQUIRED, 'Fail when this manifest file differs from what the code declares');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Fail while any declared topic is missing from the broker');
        $this->addOption('wait', null, InputOption::VALUE_REQUIRED, 'With --check: keep checking for up to this many seconds', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $manifest = KafkaTopicManifest::fromRegistries($this->transports, $this->consumers);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $write = $input->getOption('write');
        if (\is_string($write) && $write !== '') {
            if (file_put_contents($write, $manifest->render()) === false) {
                $output->writeln(sprintf('<error>Cannot write %s.</error>', $write));

                return Command::FAILURE;
            }
            $output->writeln(sprintf('<info>%d topic(s) written to %s.</info>', \count($manifest->topics), $write));

            return Command::SUCCESS;
        }

        $diff = $input->getOption('diff');
        if (\is_string($diff) && $diff !== '') {
            $contents = is_file($diff) ? file_get_contents($diff) : false;
            if ($contents === $manifest->render()) {
                $output->writeln(sprintf('<info>%s lists the %d declared topic(s).</info>', $diff, \count($manifest->topics)));

                return Command::SUCCESS;
            }
            $listed = $contents === false ? [] : KafkaTopicManifest::parse($contents);
            $output->writeln(sprintf(
                '<error>%s is not what the code declares (missing: %s; not declared: %s). Run vortos:kafka:topics --write=%s</error>',
                $diff,
                implode(', ', array_diff($manifest->topics, $listed)) ?: 'none',
                implode(', ', array_diff($listed, $manifest->topics)) ?: 'none',
                $diff,
            ));

            return Command::FAILURE;
        }

        if ((bool) $input->getOption('check')) {
            return $this->check($manifest, max(0, (int) $input->getOption('wait')), $output);
        }

        foreach ($manifest->topics as $topic) {
            $output->writeln($topic);
        }

        return Command::SUCCESS;
    }

    private function check(KafkaTopicManifest $manifest, int $waitSeconds, OutputInterface $output): int
    {
        $transport = $this->firstKafkaTransport();
        if ($transport === null) {
            $output->writeln('<info>No Kafka transport is registered: nothing to check.</info>');

            return Command::SUCCESS;
        }

        $deadline = time() + $waitSeconds;
        do {
            try {
                $missing = $manifest->missingFrom($this->lister->topics($transport, 10_000));
                $problem = $missing === [] ? null : 'missing from the broker: ' . implode(', ', $missing);
            } catch (Throwable $e) {
                $problem = 'cannot read the broker\'s topics: ' . $e->getMessage();
            }
            if ($problem === null) {
                $output->writeln(sprintf('<info>All %d declared topic(s) exist on the broker.</info>', \count($manifest->topics)));

                return Command::SUCCESS;
            }
            if (time() >= $deadline) {
                break;
            }
            sleep(5);
        } while (true);

        $output->writeln(sprintf('<error>Kafka topics: %s. The broker creates them from its topics manifest; is it current and synced?</error>', $problem));

        return Command::FAILURE;
    }

    /** @return array<string, mixed>|null */
    private function firstKafkaTransport(): ?array
    {
        foreach ($this->transports->all() as $transport) {
            if (($transport['driver'] ?? null) === 'kafka') {
                return $transport;
            }
        }

        return null;
    }
}
