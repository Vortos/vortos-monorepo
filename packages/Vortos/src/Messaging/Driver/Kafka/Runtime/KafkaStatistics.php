<?php

declare(strict_types=1);

namespace Vortos\Messaging\Driver\Kafka\Runtime;

/**
 * The offsets librdkafka already knows, for lag reporting without asking the broker.
 *
 * librdkafka keeps every assigned partition's high watermark (from its fetch responses) and the
 * group's committed offset (from its own commits and offset fetches), and hands them over as a
 * statistics document every `statistics.interval.ms`, delivered from inside consume(). Reading lag
 * from that costs nothing.
 *
 * The alternative it replaces — queryWatermarkOffsets() and getCommittedOffsets() per partition —
 * is a blocking request on the consumer's own connection, queued behind the in-flight fetch
 * long-poll (`fetch.wait.max.ms`). In a process serving many consumers in one loop, sixteen
 * consumers of three partitions made every sampling round ~21 s of waiting, longer than the sample
 * interval itself, so every pass sampled again and each consumer took one message per ~22 s.
 *
 * Fed by the client's stats callback (see KafkaConsumerFactory); read by KafkaConsumer.
 */
final class KafkaStatistics
{
    /**
     * A reading older than this many intervals is not a reading: the client stopped emitting
     * (disconnected, closed), and a stale lag would read as current.
     */
    private const STALE_AFTER_INTERVALS = 3;

    /** @var array<string, array<int, array{hi: ?int, committed: ?int}>> */
    private array $partitions = [];

    private ?int $receivedAtNs = null;

    public function __construct(
        private readonly int $intervalMs,
        /** @var \Closure(): int|null */
        private readonly ?\Closure $clock = null,
    ) {}

    /** The statistics document librdkafka emitted, as JSON. Malformed input changes nothing. */
    public function record(string $json): void
    {
        try {
            $doc = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        if (!is_array($doc) || !is_array($doc['topics'] ?? null)) {
            return;
        }

        $partitions = [];
        foreach ($doc['topics'] as $topic => $t) {
            if (!is_array($t) || !is_array($t['partitions'] ?? null)) {
                continue;
            }
            foreach ($t['partitions'] as $p) {
                // Partition -1 is librdkafka's internal unassigned-partition bucket, not a partition.
                if (!is_array($p) || !is_int($p['partition'] ?? null) || $p['partition'] < 0) {
                    continue;
                }
                $partitions[(string) $topic][$p['partition']] = [
                    'hi'        => self::offset($p['hi_offset'] ?? null),
                    'committed' => self::offset($p['committed_offset'] ?? null),
                ];
            }
        }

        $this->partitions   = $partitions;
        $this->receivedAtNs = $this->now();
    }

    /** The partition's high watermark as of the latest reading, or null when unknown or stale. */
    public function highWatermark(string $topic, int $partition): ?int
    {
        return $this->fresh() ? ($this->partitions[$topic][$partition]['hi'] ?? null) : null;
    }

    /** The group's committed offset on the partition, or null when unknown, never committed, or stale. */
    public function committedOffset(string $topic, int $partition): ?int
    {
        return $this->fresh() ? ($this->partitions[$topic][$partition]['committed'] ?? null) : null;
    }

    private function fresh(): bool
    {
        return $this->receivedAtNs !== null
            && ($this->now() - $this->receivedAtNs) <= self::STALE_AFTER_INTERVALS * $this->intervalMs * 1_000_000;
    }

    /** librdkafka reports an unknown offset as a negative sentinel (-1001); that is no offset. */
    private static function offset(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : hrtime(true);
    }
}
