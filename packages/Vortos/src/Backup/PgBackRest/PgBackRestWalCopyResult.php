<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

/** One copier tick: files copied, files still to copy (null: unknown, the listing failed), and why it stopped. */
final readonly class PgBackRestWalCopyResult
{
    public function __construct(
        public int $copied,
        public ?int $pending,
        public ?string $error,
    ) {}

    public function succeeded(): bool
    {
        return $this->error === null;
    }
}
