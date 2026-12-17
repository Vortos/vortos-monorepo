<?php

declare(strict_types=1);

namespace Vortos\Backup\Runtime;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * {@see BackupRunFailureLogInterface} on the framework's `backup_run_failure` table.
 *
 * Retention is applied on write: the table only grows when something fails, so pruning each time a row is
 * added bounds it without a schedule of its own to forget, and an idle table needs no pruning.
 */
final class DbalBackupRunFailureLog implements BackupRunFailureLogInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
        private readonly ClockInterface $clock,
        private readonly int $retentionDays = 90,
    ) {
        if ($retentionDays < 1) {
            throw new InvalidArgumentException('Backup failure records must be kept at least one day.');
        }
    }

    public function record(BackupRunFailure $failure): void
    {
        $this->connection->insert($this->table, [
            'id' => $failure->id,
            'schedule' => $failure->schedule,
            'type' => $failure->type,
            'repository' => $failure->repository,
            'occurrence' => $failure->occurrence?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'attempt' => $failure->attempt,
            'gave_up' => $failure->gaveUp,
            'error' => $failure->error,
            'failed_at' => $failure->failedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ], ['gave_up' => ParameterType::BOOLEAN]);

        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $this->retentionDays))->setTimezone(new DateTimeZone('UTC'));
        $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE failed_at < :cutoff', $this->table),
            ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );
    }

    public function recent(int $limit, ?DateTimeImmutable $since = null): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->table)
            ->orderBy('failed_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, $limit));
        if ($since !== null) {
            $query->where('failed_at >= :since')->setParameter('since', $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }

        $utc = new DateTimeZone('UTC');
        $failures = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $failures[] = new BackupRunFailure(
                id: (string) $row['id'],
                schedule: (string) $row['schedule'],
                type: (string) $row['type'],
                repository: (string) $row['repository'],
                occurrence: $row['occurrence'] !== null ? new DateTimeImmutable((string) $row['occurrence'], $utc) : null,
                attempt: (int) $row['attempt'],
                gaveUp: (bool) $row['gave_up'],
                error: (string) $row['error'],
                failedAt: new DateTimeImmutable((string) $row['failed_at'], $utc),
            );
        }

        return $failures;
    }
}
