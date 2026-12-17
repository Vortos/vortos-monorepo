<?php

declare(strict_types=1);

namespace Vortos\Metrics\AutoInstrumentation;

use Vortos\Metrics\Definition\MetricDefinition;
use Vortos\Metrics\Definition\MetricDefinitionProviderInterface;

/**
 * Definitions for every backup gauge vortos-backup emits: freshness
 * ({@see \Vortos\Backup\Observability\BackupFreshnessCollector}), restore drills
 * ({@see \Vortos\Backup\Observability\DrillOutcomeCollector}) and recovery objectives
 * ({@see \Vortos\Backup\Observability\RecoveryObjectivesCollector}).
 *
 * Declared here, like every other framework metric, because an undeclared metric throws
 * MetricNotDefinedException at the call site — and in production FailSafeMetrics turns that into a
 * silently missing series, which is how the drill and RPO/RTO gauges went unpublished. Every
 * FrameworkMetric case must have a definition; FrameworkMetricDefinitionCoverageTest enforces it.
 */
final class BackupMetricDefinitions implements MetricDefinitionProviderInterface
{
    public function definitions(): array
    {
        return [
            MetricDefinition::gauge(
                'backup_present',
                '1 when at least one backup exists for this engine and environment, 0 when none has ever been recorded.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_last_success_age_seconds',
                'Seconds since the newest recorded backup — the dead-man signal for a backup schedule that stopped running rather than started failing.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_last_success_size_bytes',
                'Size of the newest recorded backup; a sudden collapse means a backup that "succeeded" but captured nothing.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_drill_last_outcome',
                '1 when the newest restore drill of this kind restored the data, 0 when it did not.',
                ['engine', 'environment', 'kind'],
            ),
            MetricDefinition::gauge(
                'backup_drill_last_rto_ms',
                'How long the newest restore drill of this kind took to restore, in milliseconds.',
                ['engine', 'environment', 'kind'],
            ),
            MetricDefinition::gauge(
                'backup_drill_last_age_seconds',
                'Seconds since the newest restore drill of this kind started — catches a drill that stopped running.',
                ['engine', 'environment', 'kind'],
            ),
            MetricDefinition::gauge(
                'backup_drill_wal_segments_replayed',
                'WAL segments the newest point-in-time drill replayed.',
                ['engine', 'environment', 'kind'],
            ),
            MetricDefinition::gauge(
                'backup_drill_restore_point_age_seconds',
                'Age of the newest physical base backup, the anchor a point-in-time recovery replays from.',
                ['engine', 'environment', 'kind'],
            ),
            MetricDefinition::gauge(
                'backup_rpo_objective_seconds',
                'The declared recovery point objective.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_rpo_exposure_seconds',
                'Measured recovery point exposure: how much committed data a loss now would take with it.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_rto_objective_seconds',
                'The declared recovery time objective.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_rto_projected_seconds',
                'Projected recovery time from the newest backup, from the last drill\'s measured replay cost.',
                ['engine', 'environment'],
            ),
            MetricDefinition::gauge(
                'backup_rto_projected_at_next_anchor_seconds',
                'Projected recovery time just before the next scheduled backup, the worst point of the cycle.',
                ['engine', 'environment'],
            ),
        ];
    }
}
