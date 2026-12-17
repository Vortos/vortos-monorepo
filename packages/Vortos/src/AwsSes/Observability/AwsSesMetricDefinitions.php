<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Observability;

use Vortos\Metrics\Definition\MetricDefinition;
use Vortos\Metrics\Definition\MetricDefinitionProviderInterface;

/**
 * The metrics {@see \Vortos\AwsSes\Middleware\MetricsMiddleware} records on every send attempt.
 *
 * Declared by the package that emits them, so an application no longer has to copy them into its own
 * config/metrics.php. An application that still declares them identically keeps booting: the registry
 * accepts a declaration repeated with the same shape.
 */
final class AwsSesMetricDefinitions implements MetricDefinitionProviderInterface
{
    public function definitions(): array
    {
        return [
            MetricDefinition::counter(
                'vortos_aws_ses_send_total',
                'Total AWS SES email send attempts by driver and outcome.',
                ['driver', 'status'],
            ),
            MetricDefinition::histogram(
                'vortos_aws_ses_send_duration_ms',
                'AWS SES email send duration in milliseconds.',
                [],
                [10, 25, 50, 100, 250, 500, 1000, 2500],
            ),
        ];
    }
}
