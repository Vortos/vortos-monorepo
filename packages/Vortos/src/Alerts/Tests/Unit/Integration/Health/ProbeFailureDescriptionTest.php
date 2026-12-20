<?php

declare(strict_types=1);

namespace Vortos\Alerts\Tests\Unit\Integration\Health;

use PHPUnit\Framework\TestCase;
use Vortos\Alerts\Integration\Health\ProbeFailureDescription;
use Vortos\Health\Probe\ProbeKind;
use Vortos\Health\Probe\ProbeResult;

final class ProbeFailureDescriptionTest extends TestCase
{
    public function test_the_code_comes_with_the_facts_the_probe_reported(): void
    {
        $result = ProbeResult::fail('payment-reviews', ProbeKind::Monitoring, 1.0, 'payments_awaiting_review', [
            'open' => 2,
            'command' => 'bin/console app:payments:reviews',
        ]);

        self::assertSame(
            'payments_awaiting_review — open: 2, command: bin/console app:payments:reviews',
            ProbeFailureDescription::of($result),
        );
    }

    public function test_nested_detail_is_counted_never_dumped(): void
    {
        $result = ProbeResult::fail('x', ProbeKind::Monitoring, 1.0, 'rows_found', [
            'rows' => [['email' => 'a@example.com'], ['email' => 'b@example.com']],
            'stale' => true,
            'oldest' => null,
        ]);

        $text = ProbeFailureDescription::of($result);

        self::assertSame('rows_found — rows: 2 item(s), stale: yes, oldest: none', $text);
        self::assertStringNotContainsString('example.com', $text);
    }

    public function test_a_probe_with_no_detail_reads_as_its_code(): void
    {
        self::assertSame('down', ProbeFailureDescription::of(ProbeResult::fail('x', ProbeKind::Monitoring, 1.0, 'down')));
    }

    public function test_long_detail_is_cut(): void
    {
        $result = ProbeResult::fail('x', ProbeKind::Monitoring, 1.0, 'long', ['text' => str_repeat('a', 2_000)]);

        self::assertSame(600, mb_strlen(ProbeFailureDescription::of($result)));
    }
}
