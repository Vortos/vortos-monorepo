<?php

declare(strict_types=1);

namespace Vortos\Health\Probe;

/**
 * A probe that says whether its dependency is critical to the gate it belongs to.
 *
 * Non-critical means "degraded, not down": the aggregator reports its failure, timeout or exception as a
 * warning instead of failing the gate. A probe that does not implement this is critical. The check's
 * own verdict is the probe's business (LegacyHealthCheckProbe already turns an unhealthy non-critical
 * check into a warning); this interface is what lets the aggregator apply the same rule to the outcomes
 * only it sees — a probe that overran its deadline or threw.
 */
interface CriticalityAwareProbeInterface
{
    public function isCritical(): bool;
}
