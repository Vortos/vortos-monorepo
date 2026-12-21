<?php

declare(strict_types=1);

namespace Vortos\Metrics\Tests\AutoInstrumentation;

use PHPUnit\Framework\TestCase;
use Vortos\Metrics\AutoInstrumentation\UnscopedTenantAccessMetrics;
use Vortos\Metrics\Contract\CounterInterface;
use Vortos\Metrics\Contract\MetricsInterface;
use Vortos\Metrics\Telemetry\FrameworkTelemetry;

final class UnscopedTenantAccessMetricsTest extends TestCase
{
    public function test_counts_one_by_table_and_verb_without_the_entry_point(): void
    {
        $counter = $this->createMock(CounterInterface::class);
        $counter->expects($this->once())->method('increment')->with(1.0);

        $metrics = $this->createMock(MetricsInterface::class);
        $metrics->expects($this->once())
            ->method('counter')
            ->with('tenancy_unscoped_access_total', ['table' => 'entries', 'verb' => 'select'])
            ->willReturn($counter);

        (new UnscopedTenantAccessMetrics(new FrameworkTelemetry($metrics)))
            ->unscopedTenantAccess('GET /api/public/entries/{id}', 'entries', 'select');
    }
}
