<?php

declare(strict_types=1);

namespace Vortos\Backup\Runtime;

use DateTimeImmutable;

/** Where the backup worker keeps the reason for each failed attempt, for a bounded window. */
interface BackupRunFailureLogInterface
{
    /** Record one failed attempt and drop the rows older than the retention window. */
    public function record(BackupRunFailure $failure): void;

    /** @return list<BackupRunFailure> newest first */
    public function recent(int $limit, ?DateTimeImmutable $since = null): array;
}
