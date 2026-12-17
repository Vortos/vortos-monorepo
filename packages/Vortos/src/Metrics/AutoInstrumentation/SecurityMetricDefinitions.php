<?php

declare(strict_types=1);

namespace Vortos\Metrics\AutoInstrumentation;

use Vortos\Metrics\Definition\MetricDefinition;
use Vortos\Metrics\Definition\MetricDefinitionProviderInterface;

final class SecurityMetricDefinitions implements MetricDefinitionProviderInterface
{
    public function definitions(): array
    {
        return [
            MetricDefinition::counter(
                'security_events_total',
                'Total security events grouped by low-cardinality event name.',
                ['event'],
            ),
            MetricDefinition::counter(
                'rate_limit_allowed_total',
                'Total requests allowed by rate limit enforcement.',
                ['policy', 'scope', 'controller'],
            ),
            MetricDefinition::counter(
                'rate_limit_blocked_total',
                'Total requests blocked by rate limit enforcement.',
                ['policy', 'scope', 'controller'],
            ),
            MetricDefinition::counter(
                'rate_limit_store_unavailable_total',
                'Rate limit checks that could not reach their store, decided by the scope\'s failure mode.',
                ['policy', 'scope', 'controller'],
            ),
            MetricDefinition::counter(
                'quota_allowed_total',
                'Total requests allowed by quota enforcement.',
                ['quota', 'bucket', 'period', 'controller'],
            ),
            MetricDefinition::counter(
                'quota_blocked_total',
                'Total requests blocked by quota enforcement.',
                ['quota', 'bucket', 'period', 'controller'],
            ),
            MetricDefinition::counter(
                'quota_consumed_total',
                'Total quota units consumed.',
                ['quota', 'bucket', 'period', 'controller'],
            ),
            MetricDefinition::counter(
                'feature_access_allowed_total',
                'Total requests allowed by feature access enforcement.',
                ['feature', 'policy', 'controller'],
            ),
            // `reason` carries the FeatureAccessDecision name, which is what
            // separates a plan that lacks the feature from one that lapsed. The
            // middleware always emitted it; the definition omitted it, and an
            // exact-match registry turned every denial into a 500.
            MetricDefinition::counter(
                'feature_access_denied_total',
                'Total requests denied by feature access enforcement.',
                ['feature', 'policy', 'controller', 'reason'],
            ),
            MetricDefinition::counter(
                'feature_flag_evaluations_total',
                'Total feature flag evaluations grouped by flag and result.',
                ['flag', 'result', 'controller'],
            ),
        ];
    }
}
