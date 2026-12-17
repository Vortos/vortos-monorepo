<?php

declare(strict_types=1);

namespace Vortos\Payments\Exception;

/**
 * A verified notification about money that cannot be read.
 *
 * Thrown rather than skipped, so the inbox retries it and then dead-letters it where a
 * person sees it. Skipping would lose a payment without a trace.
 */
final class UnreadableNotificationException extends PaymentsException
{
    public static function for(string $gatewayId, string $what, string $eventId): self
    {
        return new self(sprintf('%s notification %s: %s; refusing to guess what moved.', $gatewayId, $eventId, $what));
    }
}
