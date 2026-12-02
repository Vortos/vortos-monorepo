<?php

declare(strict_types=1);

namespace Vortos\Messaging\Tests\Driver\Kafka\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * A lag sample must never make a broker request.
 *
 * A shared consumer process serves every consumer from one loop, so a blocking call in a sample
 * stalls all of them. queryWatermarkOffsets() and getCommittedOffsets() each wait behind the
 * connection's in-flight fetch long-poll (~0.44 s); sixteen consumers of three partitions made every
 * round ~21 s, and each consumer handled one message per ~22 s. Lag is read from the client's own
 * statistics instead (KafkaStatistics), which the factory wires to the stats callback.
 */
final class LagSampleMakesNoBrokerRequestTest extends TestCase
{
    private const KAFKA = __DIR__ . '/../../../../Driver/Kafka';

    public function test_the_consumer_never_queries_offsets_from_the_broker(): void
    {
        $source = (string) file_get_contents(self::KAFKA . '/Runtime/KafkaConsumer.php');

        foreach (['queryWatermarkOffsets', 'getCommittedOffsets', 'offsetsForTimes'] as $blocking) {
            self::assertStringNotContainsString($blocking, $source, "KafkaConsumer must not call {$blocking}(): it blocks the shared loop.");
        }
    }

    public function test_the_factory_feeds_lag_from_the_clients_statistics(): void
    {
        $source = (string) file_get_contents(self::KAFKA . '/Factory/KafkaConsumerFactory.php');

        self::assertStringContainsString("'statistics.interval.ms'", $source);
        self::assertStringContainsString('setStatsCb(', $source);
        self::assertStringContainsString('$statistics->record($json)', $source);
    }
}
