<?php

declare(strict_types=1);

namespace Vortos\Metrics\AutoInstrumentation;

use Vortos\Metrics\Telemetry\FrameworkTelemetry;
use Vortos\Observability\Config\ObservabilityModule;
use Vortos\Observability\Telemetry\FrameworkMetric;
use Vortos\Observability\Telemetry\FrameworkMetricLabels;
use Vortos\Observability\Telemetry\MetricLabel;
use Vortos\Observability\Telemetry\MetricLabelValue;
use Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessListener;

/**
 * Counts tenant-table use with no tenant scope, by table and verb, so an alert fires on the first one.
 *
 * The entry point is left to the log line beside it: a route label here would multiply series by every
 * route, and the table is enough to page on. Only ever incremented by one, never created at zero.
 */
final class UnscopedTenantAccessMetrics implements UnscopedTenantAccessListener
{
    public function __construct(private readonly FrameworkTelemetry $telemetry) {}

    public function unscopedTenantAccess(string $entry, string $table, string $verb): void
    {
        $this->telemetry->increment(
            ObservabilityModule::Persistence,
            FrameworkMetric::TenancyUnscopedAccessTotal,
            FrameworkMetricLabels::of(
                MetricLabelValue::of(MetricLabel::Table, $table),
                MetricLabelValue::of(MetricLabel::Verb, $verb),
            ),
        );
    }
}
