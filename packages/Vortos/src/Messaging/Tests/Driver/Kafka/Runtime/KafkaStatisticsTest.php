<?php

declare(strict_types=1);

namespace Vortos\Messaging\Tests\Driver\Kafka\Runtime;

use PHPUnit\Framework\TestCase;
use Vortos\Messaging\Driver\Kafka\Runtime\KafkaStatistics;

/**
 * Lag comes from the offsets librdkafka already holds, handed over as its statistics document — so
 * reporting it never waits on the broker. These pin how that document is read.
 */
final class KafkaStatisticsTest extends TestCase
{
    private int $now = 0;

    private function stats(): KafkaStatistics
    {
        return new KafkaStatistics(15_000, fn (): int => $this->now);
    }

    private static function doc(array $partitions): string
    {
        return json_encode(['name' => 'rdkafka#consumer-1', 'topics' => [
            'registration.entry.approved' => ['topic' => 'registration.entry.approved', 'partitions' => $partitions],
        ]], \JSON_THROW_ON_ERROR);
    }

    public function test_it_reads_each_partitions_high_watermark_and_committed_offset(): void
    {
        $s = $this->stats();
        $s->record(self::doc([
            '0' => ['partition' => 0, 'hi_offset' => 120, 'committed_offset' => 100],
            '1' => ['partition' => 1, 'hi_offset' => 7, 'committed_offset' => 7],
        ]));

        self::assertSame(120, $s->highWatermark('registration.entry.approved', 0));
        self::assertSame(100, $s->committedOffset('registration.entry.approved', 0));
        self::assertSame(7, $s->highWatermark('registration.entry.approved', 1));
    }

    /** librdkafka's -1001 means "unknown"; reading it as an offset would invent a huge backlog. */
    public function test_an_unknown_offset_is_no_offset(): void
    {
        $s = $this->stats();
        $s->record(self::doc(['0' => ['partition' => 0, 'hi_offset' => -1001, 'committed_offset' => -1001]]));

        self::assertNull($s->highWatermark('registration.entry.approved', 0));
        self::assertNull($s->committedOffset('registration.entry.approved', 0));
    }

    public function test_the_internal_unassigned_bucket_is_not_a_partition(): void
    {
        $s = $this->stats();
        $s->record(self::doc(['-1' => ['partition' => -1, 'hi_offset' => 5, 'committed_offset' => 1]]));

        self::assertNull($s->highWatermark('registration.entry.approved', -1));
    }

    public function test_nothing_is_known_before_the_first_document(): void
    {
        self::assertNull($this->stats()->highWatermark('registration.entry.approved', 0));
    }

    /** A client that stopped emitting must not keep reporting its last lag as current. */
    public function test_a_stale_reading_is_no_reading(): void
    {
        $s = $this->stats();
        $s->record(self::doc(['0' => ['partition' => 0, 'hi_offset' => 9, 'committed_offset' => 3]]));

        $this->now += 3 * 15_000 * 1_000_000;
        self::assertSame(9, $s->highWatermark('registration.entry.approved', 0));

        $this->now += 1;
        self::assertNull($s->highWatermark('registration.entry.approved', 0));
        self::assertNull($s->committedOffset('registration.entry.approved', 0));
    }

    public function test_a_malformed_document_leaves_the_last_reading_alone(): void
    {
        $s = $this->stats();
        $s->record(self::doc(['0' => ['partition' => 0, 'hi_offset' => 9, 'committed_offset' => 3]]));
        $s->record('{not json');
        $s->record('{"topics": 5}');

        self::assertSame(9, $s->highWatermark('registration.entry.approved', 0));
    }
}
