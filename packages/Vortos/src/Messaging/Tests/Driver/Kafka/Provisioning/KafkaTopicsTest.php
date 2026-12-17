<?php

declare(strict_types=1);

namespace Vortos\Messaging\Tests\Driver\Kafka\Provisioning;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vortos\Messaging\Attribute\MessagingConfig;
use Vortos\Messaging\Attribute\RegisterConsumer;
use Vortos\Messaging\Attribute\RegisterTransport;
use Vortos\Messaging\DependencyInjection\Compiler\MessagingConfigCompilerPass;
use Vortos\Messaging\Definition\Consumer\AbstractConsumerDefinition;
use Vortos\Messaging\Definition\Transport\AbstractTransportDefinition;
use Vortos\Messaging\Driver\Kafka\Command\KafkaTopicsCommand;
use Vortos\Messaging\Driver\Kafka\Definition\KafkaConsumerDefinition;
use Vortos\Messaging\Driver\Kafka\Definition\KafkaTransportDefinition;
use Vortos\Messaging\Driver\Kafka\Provisioning\KafkaTopicListerInterface;
use Vortos\Messaging\Driver\Kafka\Provisioning\KafkaTopicManifest;
use Vortos\Messaging\Registry\ConsumerRegistry;
use Vortos\Messaging\Registry\TransportRegistry;

#[MessagingConfig]
final class UnregisteredDlqMessagingConfigFixture
{
    #[RegisterTransport]
    public function transport(): AbstractTransportDefinition
    {
        return KafkaTransportDefinition::create('orders.placed')->dsn('kafka://x:9092')->topic('orders.placed');
    }

    #[RegisterConsumer]
    public function consumer(): AbstractConsumerDefinition
    {
        return KafkaConsumerDefinition::create('orders.placed')->groupId('g')->dlq('orders.placed.dlq');
    }
}

/**
 * Topics exist because the application declares them: the manifest lists them, the broker's provisioning creates
 * them, and the deploy refuses to cut over while one is missing.
 */
final class KafkaTopicsTest extends TestCase
{
    public function testTheManifestListsEveryKafkaTopicOnceSorted(): void
    {
        $manifest = KafkaTopicManifest::fromRegistries($this->transports(), new ConsumerRegistry([]));

        self::assertSame(['a.created', 'b.updated'], $manifest->topics);
        self::assertSame(KafkaTopicManifest::HEADER . "a.created\nb.updated\n", $manifest->render());
        self::assertSame(['a.created', 'b.updated'], KafkaTopicManifest::parse($manifest->render()));
        self::assertSame(['b.updated'], $manifest->missingFrom(['a.created', 'something.else']));
    }

    public function testADeadLetterTransportThatIsNotRegisteredIsRefused(): void
    {
        $this->expectExceptionMessage("dead-letters to 'b.updated.dlq', which is no registered transport");

        KafkaTopicManifest::fromRegistries($this->transports(), new ConsumerRegistry(['b.updated' => ['transport' => 'b.updated', 'dlq' => 'b.updated.dlq']]));
    }

    public function testTheContainerRefusesToBuildWithAnUnregisteredDeadLetterTransport(): void
    {
        $container = new ContainerBuilder();
        $container->register(UnregisteredDlqMessagingConfigFixture::class, UnregisteredDlqMessagingConfigFixture::class)->addTag('vortos.messaging_config');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("dead-letters to transport 'orders.placed.dlq', which is not registered");

        (new MessagingConfigCompilerPass())->process($container);
    }

    public function testCheckFailsWhileATopicIsMissingAndPassesOnceItExists(): void
    {
        $broker = ['a.created'];
        $tester = $this->tester(function () use (&$broker): array {
            return $broker;
        });

        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertStringContainsString('missing from the broker: b.updated', $tester->getDisplay());

        $broker[] = 'b.updated';
        self::assertSame(0, $tester->execute(['--check' => true]));
    }

    public function testCheckFailsWhenTheBrokerCannotBeRead(): void
    {
        $tester = $this->tester(static fn (): array => throw new \RuntimeException('Local: Broker transport failure'));

        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertStringContainsString('cannot read the broker\'s topics: Local: Broker transport failure', $tester->getDisplay());
    }

    public function testDiffFailsOnAStaleManifestAndWriteFixesIt(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'topics');
        self::assertIsString($file);
        file_put_contents($file, KafkaTopicManifest::HEADER . "a.created\nold.topic\n");
        $tester = $this->tester(static fn (): array => []);

        self::assertSame(1, $tester->execute(['--diff' => $file]));
        self::assertStringContainsString('missing: b.updated; not declared: old.topic', $tester->getDisplay());

        self::assertSame(0, $tester->execute(['--write' => $file]));
        self::assertSame(0, $tester->execute(['--diff' => $file]));
        unlink($file);
    }

    private function transports(): TransportRegistry
    {
        $kafka = static fn (string $topic): array => ['driver' => 'kafka', 'dsn' => 'kafka://x:9092', 'subscription' => ['topic' => $topic]];

        return new TransportRegistry([
            'b.updated' => $kafka('b.updated'),
            'a.created' => $kafka('a.created'),
            'b.updated.again' => $kafka('b.updated'),
            'memory' => ['driver' => 'in_memory', 'subscription' => ['topic' => 'not.kafka']],
        ]);
    }

    private function tester(\Closure $topics): CommandTester
    {
        $lister = new class ($topics) implements KafkaTopicListerInterface {
            public function __construct(private \Closure $topics) {}

            public function topics(array $transport, int $timeoutMs): array
            {
                return ($this->topics)();
            }
        };

        return new CommandTester(new KafkaTopicsCommand($this->transports(), new ConsumerRegistry([]), $lister));
    }
}
