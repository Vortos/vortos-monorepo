<?php

declare(strict_types=1);

namespace Vortos\Alerts\Integration\Health;

use Vortos\Health\Probe\ProbeResult;

/**
 * The text an alert carries for a failing probe: its error code and the facts the probe reported with it.
 *
 * The code alone ("payments_awaiting_review") tells the reader which check failed but not how badly or
 * where to look; the probe usually knows both ("open: 2, command: bin/console app:payments:reviews") and
 * puts them in its detail. Only scalar facts are shown, one level deep: nested structures are counted, not
 * dumped, so a probe that reports a list of rows cannot turn a notification into a data export. The
 * result is scrubbed again by AlertEvent::scrubbed() before any notifier sees it.
 */
final class ProbeFailureDescription
{
    private const MAX_LENGTH = 600;

    public static function of(ProbeResult $result): string
    {
        $facts = [];
        foreach ($result->detail as $key => $value) {
            $facts[] = sprintf('%s: %s', (string) $key, self::render($value));
        }

        $text = trim(($result->errorCode ?? '') . ($facts === [] ? '' : ' — ' . implode(', ', $facts)), ' —');

        return mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH - 1) . '…' : $text;
    }

    private static function render(mixed $value): string
    {
        return match (true) {
            $value === null => 'none',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \Stringable => (string) $value,
            is_countable($value) => sprintf('%d item(s)', count($value)),
            default => get_debug_type($value),
        };
    }
}
