<?php

declare(strict_types=1);

namespace Vortos\Metrics\Tests\Unit\Definition;

use PHPUnit\Framework\TestCase;
use Vortos\Metrics\Definition\KnownMetricDefinitionProviders;
use Vortos\Metrics\Definition\MetricDefinition;
use Vortos\Metrics\Definition\MetricDefinitionProviderInterface;
use Vortos\Metrics\Definition\MetricDefinitionRegistry;
use Vortos\Metrics\PHPStan\DeclaredMetricRule;
use Vortos\Observability\Telemetry\FrameworkMetric;

/**
 * Every metric the framework can emit is declared, so none is silently dropped in production.
 *
 * FrameworkTelemetry only takes FrameworkMetric cases, so "every case has a definition" covers every
 * framework emission through it. DeclaredMetricRule covers the rest at analysis time (names passed to
 * MetricsInterface directly, and the type each case is emitted as).
 */
final class FrameworkMetricDeclarationTest extends TestCase
{
    public function test_every_framework_metric_is_declared_by_a_known_provider(): void
    {
        $declared = [];
        foreach (KnownMetricDefinitionProviders::installedDefinitions() as $definition) {
            $declared[$definition->name] = true;
        }

        $missing = array_values(array_filter(
            array_map(static fn (FrameworkMetric $m): string => $m->value, FrameworkMetric::cases()),
            static fn (string $name): bool => !isset($declared[$name]),
        ));

        self::assertSame([], $missing, 'FrameworkMetric cases with no definition: they would never be published.');
    }

    public function test_every_provider_in_the_framework_is_known(): void
    {
        $root = \dirname(__DIR__, 4);
        $known = [...KnownMetricDefinitionProviders::BUILT_IN, ...KnownMetricDefinitionProviders::PACKAGES];
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!str_ends_with($path, 'MetricDefinitions.php') || str_contains($path, '/Tests/')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'implements MetricDefinitionProviderInterface')
                || preg_match('/^namespace ([^;]+);/m', $source, $ns) !== 1
                || preg_match('/^final class (\w+)/m', $source, $class) !== 1) {
                continue;
            }
            $found[] = $ns[1] . '\\' . $class[1];
        }

        self::assertNotEmpty($found);
        self::assertSame([], array_values(array_diff($found, $known)), 'A metric definition provider exists that KnownMetricDefinitionProviders does not list.');
        foreach ($known as $class) {
            self::assertTrue(is_subclass_of($class, MetricDefinitionProviderInterface::class), $class);
        }
    }

    public function test_the_known_providers_build_one_registry(): void
    {
        $registry = new MetricDefinitionRegistry(KnownMetricDefinitionProviders::installedDefinitions());

        self::assertNotEmpty($registry->all());
    }

    public function test_a_declaration_repeated_with_the_same_shape_is_one_metric(): void
    {
        $registry = new MetricDefinitionRegistry([
            MetricDefinition::counter('x_total', 'Help.', ['a']),
            MetricDefinition::counter('x_total', 'Same metric, declared again by an app.', ['a']),
        ]);

        self::assertCount(1, $registry->all());
    }

    public function test_a_name_declared_twice_with_different_shapes_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MetricDefinitionRegistry([
            MetricDefinition::counter('x_total', 'Help.', ['a']),
            MetricDefinition::counter('x_total', 'Help.', ['b']),
        ]);
    }

    public function test_the_rule_refuses_an_undeclared_name_a_wrong_type_and_wrong_labels(): void
    {
        $rule = new DeclaredMetricRule(definitions: [MetricDefinition::gauge('backup_x', 'Help.', ['engine', 'kind'])]);

        self::assertSame([], $rule->problems('gauge', 'backup_x', ['kind', 'engine']));
        self::assertSame([], $rule->problems('gauge', 'backup_x', null));
        self::assertStringContainsString('never declared', $rule->problems('gauge', 'backup_y', null)[0]);
        self::assertStringContainsString('emitted as a counter but declared as a gauge', $rule->problems('counter', 'backup_x', null)[0]);
        self::assertStringContainsString('emitted with labels [engine]', $rule->problems('gauge', 'backup_x', ['engine'])[0]);
    }
}
