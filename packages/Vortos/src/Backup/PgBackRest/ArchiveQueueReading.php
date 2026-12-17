<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

/** One look at the archive-push queue ({@see ArchiveQueueWatch}). */
final readonly class ArchiveQueueReading
{
    /** @param list<string> $notes what changed this tick, for the worker's log */
    public function __construct(
        public int $backlogBytes,
        public int $percentOfMax,
        /** Archiving succeeds and the queue is draining: an owed full backup can run now. */
        public bool $archivingHealthy,
        public array $notes = [],
    ) {}

    public static function unreadable(string $reason): self
    {
        return new self(0, 0, false, ['cannot read the archiver: ' . $reason]);
    }
}
