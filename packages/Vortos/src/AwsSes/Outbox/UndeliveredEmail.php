<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Outbox;

/** An email the outbox gave up on, as a person deciding whether to resend it needs to see it. */
final readonly class UndeliveredEmail
{
    /** @param list<string> $recipients */
    public function __construct(
        public string             $outboxId,
        public array              $recipients,
        public string             $subject,
        public int                $attemptCount,
        public ?string            $lastError,
        public \DateTimeImmutable $createdAt,
    ) {}
}
