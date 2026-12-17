<?php

declare(strict_types=1);

namespace Vortos\Paddle\Inbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Vortos\Paddle\Webhook\PaddleWebhookDispatcher;
use Vortos\Paddle\Webhook\WebhookEventFactory;

/**
 * Drains the Paddle webhook inbox: claims due pending rows, dispatches each
 * to its matching handlers, and records the outcome.
 *
 *   success            → processed
 *   handler threw      → stays pending; attempts++, next_attempt_at pushed
 *                        back with exponential backoff (base * 2^attempt, capped)
 *   attempts exhausted → dead (visible to doctor; revive via paddle:inbox:replay)
 *
 * Handlers that already completed for a row are recorded in
 * completed_handlers and skipped on retry — a multi-handler row that fails
 * halfway never re-runs the handlers that succeeded.
 *
 * ── Claiming ──────────────────────────────────────────────────────────────
 * One atomic `UPDATE ... RETURNING` over a `FOR UPDATE SKIP LOCKED` sub-select.
 * A bare SELECT ... FOR UPDATE SKIP LOCKED, which this used to run, holds its
 * locks only for that one statement under autocommit, so two workers (two
 * deploy colours overlapping, say) could both take the same row and run its
 * handlers twice. The UPDATE parks each claimed row a lease ahead, so another
 * worker leaves it alone until the lease runs out.
 *
 * ── An attempt is counted when it starts ──────────────────────────────────
 * The claim adds one to `attempts`. Counted only on a caught failure, a
 * notification that kills the worker outright (out of memory, a fatal error)
 * never added up to anything: its lease ran out, it was claimed again, and it
 * crashed the worker again, forever, without ever reaching dead. Counted at the
 * claim, the attempt is on the row before the handler runs, and a row that has
 * used them all without finishing is dead-lettered at its next claim.
 */
final class PaddleInboxWorker implements PaddleInboxWorkerInterface
{
    public function __construct(
        private readonly Connection              $connection,
        private readonly PaddleWebhookDispatcher $dispatcher,
        private readonly WebhookEventFactory     $eventFactory,
        private readonly LoggerInterface         $logger,
        private readonly string                  $table,
        private readonly int                     $batchSize          = 50,
        private readonly int                     $maxAttempts        = 5,
        private readonly int                     $backoffBaseSeconds = 60,
        private readonly int                     $backoffCapSeconds  = 3600,
    ) {}

    public function process(): int
    {
        $rows      = $this->fetchDueBatch();
        $processed = 0;

        foreach ($rows as $row) {
            if ($this->processRow($row)) {
                ++$processed;
            }
        }

        return $processed;
    }

    /**
     * How long a claimed row is held before another worker may take it. Long
     * enough for any ordinary handler run, short enough that a worker killed
     * mid-row does not strand a payment for an afternoon.
     */
    private const LEASE_SECONDS = 300;

    /** @return list<array<string, mixed>> */
    private function fetchDueBatch(): array
    {
        $now = new \DateTimeImmutable();

        $rows = $this->connection->executeQuery(
            'UPDATE ' . $this->table . '
                SET attempts = attempts + 1,
                    next_attempt_at = :lease
              WHERE id IN (
                    SELECT id
                      FROM ' . $this->table . '
                     WHERE status = :status
                       AND next_attempt_at <= :now
                     ORDER BY received_at ASC
                     LIMIT :limit
                       FOR UPDATE SKIP LOCKED
                    )
          RETURNING id, event_id, event_type, payload, attempts, completed_handlers, received_at',
            [
                'status' => InboxStatus::Pending->value,
                'now'    => $now->format('Y-m-d H:i:s'),
                'lease'  => $now->modify('+' . self::LEASE_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
                'limit'  => $this->batchSize,
            ],
            ['limit' => ParameterType::INTEGER],
        )->fetchAllAssociative();

        // RETURNING keeps no order; notifications are handled oldest first.
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['received_at'], (string) $b['received_at']) ?: ((int) $a['id'] <=> (int) $b['id']));

        return $rows;
    }

    private function processRow(array $row): bool
    {
        $id        = (int) $row['id'];
        // Already counted by the claim.
        $attempt   = (int) $row['attempts'];
        $completed = json_decode((string) ($row['completed_handlers'] ?? '[]'), true) ?: [];

        if ($attempt > $this->maxAttempts) {
            // Every attempt was used and none of them finished: each one stopped the
            // worker before it could record a result. Running it again would do the same.
            $this->markDead($id, $attempt, $completed, 'The worker stopped during every attempt; never finished.');
            $this->logger->error('paddle.inbox: row stopped the worker on every attempt, dead-lettered', [
                'id'       => $id,
                'event_id' => $row['event_id'],
                'attempts' => $attempt - 1,
            ]);

            return false;
        }

        try {
            $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $event   = $this->eventFactory->fromVerifiedPayload($payload);
        } catch (\Throwable $e) {
            // Unparseable payload can never succeed — straight to dead.
            $this->markDead($id, $attempt, $completed, 'Payload unparseable: ' . $e->getMessage());
            $this->logger->error('paddle.inbox: payload unparseable, row dead-lettered', [
                'id'       => $id,
                'event_id' => $row['event_id'],
            ]);
            return false;
        }

        foreach ($this->dispatcher->handlersFor($event->eventType) as $handler) {
            if (in_array($handler::class, $completed, true)) {
                continue;
            }

            try {
                $handler->handle($event);
                $completed[] = $handler::class;
            } catch (\Throwable $e) {
                if ($attempt >= $this->maxAttempts) {
                    $this->markDead($id, $attempt, $completed, $e->getMessage());
                    $this->logger->error('paddle.inbox: attempts exhausted, row dead-lettered', [
                        'id'         => $id,
                        'event_id'   => $row['event_id'],
                        'event_type' => $event->eventType,
                        'handler'    => $handler::class,
                        'attempts'   => $attempt,
                        'error'      => $e->getMessage(),
                    ]);
                } else {
                    $this->scheduleRetry($id, $attempt, $completed, $e->getMessage());
                    $this->logger->warning('paddle.inbox: handler failed, retry scheduled', [
                        'id'         => $id,
                        'event_id'   => $row['event_id'],
                        'event_type' => $event->eventType,
                        'handler'    => $handler::class,
                        'attempt'    => $attempt,
                        'error'      => $e->getMessage(),
                    ]);
                }

                return false;
            }
        }

        $this->markProcessed($id, $completed);
        return true;
    }

    private function markProcessed(int $id, array $completed): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . $this->table . '
             SET status = :status, completed_handlers = :completed, processed_at = :now, last_error = NULL
             WHERE id = :id',
            [
                'status'    => InboxStatus::Processed->value,
                'completed' => json_encode($completed),
                'now'       => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id'        => $id,
            ],
            ['id' => ParameterType::INTEGER],
        );
    }

    private function scheduleRetry(int $id, int $attempt, array $completed, string $error): void
    {
        $delay = min($this->backoffBaseSeconds * (2 ** ($attempt - 1)), $this->backoffCapSeconds);
        $next  = (new \DateTimeImmutable())->modify(sprintf('+%d seconds', $delay));

        $this->connection->executeStatement(
            'UPDATE ' . $this->table . '
             SET attempts = :attempts, completed_handlers = :completed,
                 last_error = :error, next_attempt_at = :next
             WHERE id = :id',
            [
                'attempts'  => $attempt,
                'completed' => json_encode($completed),
                'error'     => mb_substr($error, 0, 2000),
                'next'      => $next->format('Y-m-d H:i:s'),
                'id'        => $id,
            ],
            ['attempts' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER],
        );
    }

    private function markDead(int $id, int $attempt, array $completed, string $error): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . $this->table . '
             SET status = :status, attempts = :attempts, completed_handlers = :completed,
                 last_error = :error
             WHERE id = :id',
            [
                'status'    => InboxStatus::Dead->value,
                'attempts'  => $attempt,
                'completed' => json_encode($completed),
                'error'     => mb_substr($error, 0, 2000),
                'id'        => $id,
            ],
            ['attempts' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER],
        );
    }
}
