<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Outbox;

use Doctrine\DBAL\Connection;
use Vortos\AwsSes\Contract\EmailOutboxStoreInterface;

final class EmailOutboxStore implements EmailOutboxStoreInterface
{
    private const COLUMNS = 'id, status, message_id, attempt_count, created_at, sent_at, last_error';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $tableName,
    ) {}

    public function findById(string $outboxId): ?OutboxEntry
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . " FROM {$this->tableName} WHERE id = ?",
            [$outboxId],
        );

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function findByAwsMessageId(string $awsMessageId): ?OutboxEntry
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . " FROM {$this->tableName} WHERE message_id = ?",
            [$awsMessageId],
        );

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function undelivered(int $limit = 100): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, payload, attempt_count, last_error, created_at
               FROM {$this->tableName}
              WHERE status = 'dead'
              ORDER BY created_at
              LIMIT " . max(1, min($limit, 500)),
        );

        return array_map(static function (array $row): UndeliveredEmail {
            $payload = json_decode((string) $row['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $to      = [];
            foreach (['to', 'cc', 'bcc'] as $field) {
                foreach (is_array($payload[$field] ?? null) ? $payload[$field] : [] as $address) {
                    if (is_array($address) && is_string($address['address'] ?? null)) {
                        $to[] = $address['address'];
                    }
                }
            }

            return new UndeliveredEmail(
                outboxId:     (string) $row['id'],
                recipients:   $to,
                subject:      is_string($payload['subject'] ?? null) ? $payload['subject'] : '',
                attemptCount: (int) $row['attempt_count'],
                lastError:    isset($row['last_error']) ? (string) $row['last_error'] : null,
                createdAt:    new \DateTimeImmutable((string) $row['created_at']),
            );
        }, $rows);
    }

    public function countUndelivered(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$this->tableName} WHERE status = 'dead'");
    }

    public function requeue(string $outboxId): bool
    {
        return $this->connection->executeStatement(
            "UPDATE {$this->tableName}
                SET status = 'pending', attempt_count = 0, next_attempt_at = NULL, last_error = NULL
              WHERE id = ? AND status = 'dead'",
            [$outboxId],
        ) === 1;
    }

    public function dismiss(string $outboxId): bool
    {
        return $this->connection->executeStatement(
            "UPDATE {$this->tableName} SET status = 'dismissed' WHERE id = ? AND status = 'dead'",
            [$outboxId],
        ) === 1;
    }

    private function hydrate(array $row): OutboxEntry
    {
        return new OutboxEntry(
            outboxId:     (string) $row['id'],
            status:       OutboxStatus::from((string) $row['status']),
            awsMessageId: isset($row['message_id']) ? (string) $row['message_id'] : null,
            attemptCount: (int) $row['attempt_count'],
            createdAt:    new \DateTimeImmutable((string) $row['created_at']),
            sentAt:       isset($row['sent_at']) ? new \DateTimeImmutable((string) $row['sent_at']) : null,
            lastError:    isset($row['last_error']) ? (string) $row['last_error'] : null,
        );
    }
}
