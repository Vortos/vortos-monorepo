<?php

declare(strict_types=1);

namespace Vortos\Metrics\Definition;

use Vortos\Metrics\AutoInstrumentation\BackupMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\CacheMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\CqrsMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\HttpMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\MessagingMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\PersistenceMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\SecurityMetricDefinitions;
use Vortos\Metrics\AutoInstrumentation\SupervisorMetricDefinitions;

/**
 * Every metric definition provider the framework ships, in one place: the built-in ones this package
 * registers itself, and those the packages that emit their own metrics register when installed.
 *
 * One list, read by {@see \Vortos\Metrics\DependencyInjection\MetricsExtension} (what is registered at
 * runtime) and by {@see \Vortos\Metrics\PHPStan\DeclaredMetricRule} (what the build checks emissions
 * against), so the two cannot disagree. A test fails when a provider class exists that is not listed.
 */
final class KnownMetricDefinitionProviders
{
    /** Registered by vortos-metrics itself. */
    public const BUILT_IN = [
        BackupMetricDefinitions::class,
        CacheMetricDefinitions::class,
        CqrsMetricDefinitions::class,
        HttpMetricDefinitions::class,
        MessagingMetricDefinitions::class,
        PersistenceMetricDefinitions::class,
        SecurityMetricDefinitions::class,
        SupervisorMetricDefinitions::class,
    ];

    /** Registered by their own package's extension; present only when that package is installed. */
    public const PACKAGES = [
        'Vortos\\Audit\\Observability\\AuditMetricDefinitions',
        'Vortos\\AwsSes\\Observability\\AwsSesMetricDefinitions',
        'Vortos\\FeatureFlags\\Metrics\\FlagMetricDefinitions',
        'Vortos\\ObjectStore\\Metrics\\ObjectStoreMetricDefinitions',
        'Vortos\\Scheduler\\Observability\\SchedulerMetricDefinitions',
    ];

    /**
     * The definitions of every listed provider that is installed.
     *
     * @return list<MetricDefinition>
     */
    public static function installedDefinitions(): array
    {
        $definitions = [];
        foreach ([...self::BUILT_IN, ...self::PACKAGES] as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new $class())->definitions() as $definition) {
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }
}
