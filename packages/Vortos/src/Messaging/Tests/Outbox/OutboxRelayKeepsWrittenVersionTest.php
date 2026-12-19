<?php

declare(strict_types=1);

namespace Vortos\Messaging\Tests\Outbox;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Vortos\Messaging\Contract\ProducerInterface;
use Vortos\Messaging\Outbox\OutboxMessage;
use Vortos\Messaging\Contract\OutboxPollerInterface;
use Vortos\Messaging\Outbox\OutboxRelayWorker;
use Vortos\Messaging\Registry\TransportRegistry;

/** Today's shape of an event that has since gained a field the old rows do not have. */
final readonly class RelayedEventV2
{
    public function __construct(public string $id, public string $environment) {}
}

final class OutboxRelayKeepsWrittenVersionTest extends TestCase
{
    public function test_a_row_written_before_the_event_changed_shape_goes_out_as_written(): void
    {
        $written = '{"id":"pay-1"}';
        $sent    = [];

        $producer = new class ($sent) implements ProducerInterface {
            /** @param list<array{string, string, array<string, string>}> $sent */
            public function __construct(private array &$sent) {}

            public function produce(string $transportName, object $payload, array $headers = []): void
            {
                throw new \LogicException('A relayed row must not be rebuilt through its event class.');
            }

            public function produceBatch(string $transportName, array $payloads, array $headers = []): void
            {
                throw new \LogicException('unused');
            }

            public function produceSerialized(string $transportName, string $payload, array $headers = []): void
            {
                $this->sent[] = [$transportName, $payload, $headers];
            }
        };

        $poller = $this->createMock(OutboxPollerInterface::class);
        $poller->method('fetchPending')->willReturn([$this->row($written, schemaVersion: 1)]);
        $poller->expects(self::once())->method('markPublished')->with('row-1');
        $poller->expects(self::never())->method('markFailed');

        $relay = new OutboxRelayWorker(
            $poller,
            $producer,
            new TransportRegistry(['payments' => ['subscription' => ['topic' => 'payments']]]),
            new NullLogger(),
            null,
            [RelayedEventV2::class => ['name' => 'billing.relayed_event', 'version' => 2]],
        );

        self::assertSame(1, $relay->relay());
        self::assertCount(1, $sent);
        [$transport, $payload, $headers] = $sent[0];
        self::assertSame('payments', $transport);
        self::assertSame($written, $payload, 'The payload goes out byte for byte as it was written.');
        self::assertSame('1', $headers['schema_version'], 'Labelled with the version it was written as, so consumers upcast it.');
        self::assertStringEndsWith('.v1', $headers['payload_type']);
    }

    private function row(string $payload, int $schemaVersion): OutboxMessage
    {
        $now = new \DateTimeImmutable();

        return new OutboxMessage(
            id: 'row-1', transportName: 'payments', eventId: 'evt-1', aggregateId: 'pay-1', aggregateType: 'Payment',
            aggregateVersion: 0, payloadType: RelayedEventV2::class, schemaVersion: $schemaVersion, occurredAt: $now,
            correlationId: null, causationId: null, traceId: null, metadata: [], payload: $payload, status: 'pending',
            attemptCount: 0, createdAt: $now, publishedAt: null, nextAttemptAt: null, failureReason: null,
        );
    }
}
