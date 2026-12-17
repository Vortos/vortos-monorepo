<?php

declare(strict_types=1);

namespace Vortos\Metrics\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Vortos\Metrics\Contract\MetricsInterface;
use Vortos\Metrics\Definition\KnownMetricDefinitionProviders;
use Vortos\Metrics\Definition\MetricDefinition;
use Vortos\Metrics\DependencyInjection\VortosMetricsConfig;
use Vortos\Metrics\Telemetry\FrameworkTelemetry;

/**
 * Declare-then-emit, checked when the code is analysed instead of when it runs.
 *
 * Recording a metric that is not declared throws MetricNotDefinedException; in production
 * FailSafeMetrics turns that into a no-op and one log line, so the series is simply never published.
 * That is how seven backup gauges (the restore drill outcome, RPO and RTO) went unpublished for weeks
 * with nothing failing. This rule makes the same mistake a build failure:
 *
 *  - `MetricsInterface::counter|gauge|histogram($name, $labels)`: the name must be a constant string,
 *    declared with that type, and — when the label keys are constant — with exactly those labels;
 *  - `FrameworkTelemetry::increment|observe|setGauge($module, FrameworkMetric::X, ...)`: the case must be
 *    declared as a counter, histogram or gauge respectively.
 *
 * Declarations are the framework's providers ({@see KnownMetricDefinitionProviders}) plus each
 * application config file given (config/metrics.php). Classes that implement MetricsInterface
 * themselves (decorators, adapters) pass names through and are not checked.
 *
 * @implements Rule<Expr>
 */
final class DeclaredMetricRule implements Rule
{
    private const EMITTERS = ['counter' => 'counter', 'gauge' => 'gauge', 'histogram' => 'histogram'];

    private const TELEMETRY = ['increment' => 'counter', 'observe' => 'histogram', 'setGauge' => 'gauge'];

    /** @var array<string, MetricDefinition>|null */
    private ?array $declared = null;

    /**
     * @param list<string>          $configFiles application metric configs (closures taking VortosMetricsConfig)
     * @param list<MetricDefinition>|null $definitions explicit declarations instead of providers + config files (tests)
     */
    public function __construct(
        private readonly array $configFiles = [],
        private readonly ?array $definitions = null,
    ) {}

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ((!$node instanceof MethodCall && !$node instanceof NullsafeMethodCall) || !$node->name instanceof Node\Identifier) {
            return [];
        }
        $receiver = TypeCombinator::removeNull($scope->getType($node->var));
        $method = $node->name->toString();
        $args = $node->getArgs();

        if (isset(self::EMITTERS[$method]) && $args !== []) {
            if (!(new ObjectType(MetricsInterface::class))->isSuperTypeOf($receiver)->yes()) {
                return [];
            }
            // Pass-through code forwards names it is given: adapters and decorators (they implement
            // MetricsInterface) and FrameworkTelemetry, whose callers are checked instead.
            $class = $scope->getClassReflection();
            if ($class !== null && ($class->implementsInterface(MetricsInterface::class) || $class->getName() === FrameworkTelemetry::class)) {
                return [];
            }

            $names = $scope->getType($args[0]->value)->getConstantStrings();
            if ($names === []) {
                return [$this->error(sprintf('The name passed to %s() is not a constant string, so whether it is declared cannot be checked. Use a literal or a class constant.', $method))];
            }
            $labels = isset($args[1]) ? $this->constantKeys($scope->getType($args[1]->value)) : [];

            $errors = [];
            foreach ($names as $name) {
                foreach ($this->problems(self::EMITTERS[$method], $name->getValue(), $labels) as $problem) {
                    $errors[] = $this->error($problem);
                }
            }

            return $errors;
        }

        if (isset(self::TELEMETRY[$method]) && isset($args[1])
            && (new ObjectType(FrameworkTelemetry::class))->isSuperTypeOf($receiver)->yes()) {
            // Only a case named at the call site is checked: a parameter typed FrameworkMetric would
            // otherwise stand for every case at once.
            if (!$args[1]->value instanceof Expr\ClassConstFetch) {
                return [];
            }
            $errors = [];
            foreach ($scope->getType($args[1]->value)->getEnumCases() as $case) {
                $value = $case->getBackingValueType()?->getConstantScalarValues()[0] ?? null;
                if (!\is_string($value)) {
                    continue;
                }
                foreach ($this->problems(self::TELEMETRY[$method], $value, null) as $problem) {
                    $errors[] = $this->error($problem);
                }
            }

            return $errors;
        }

        return [];
    }

    /**
     * The pure decision, testable without an analyser.
     *
     * @param list<string>|null $labelNames the label keys the call passes, null when they are not known
     * @return list<string>
     */
    public function problems(string $type, string $name, ?array $labelNames): array
    {
        $definition = $this->declared()[$name] ?? null;
        if ($definition === null) {
            return [sprintf('Metric "%s" is emitted but never declared, so it is never published. Declare it in config/metrics.php or a MetricDefinitionProviderInterface.', $name)];
        }
        if ($definition->type->value !== $type) {
            return [sprintf('Metric "%s" is emitted as a %s but declared as a %s.', $name, $type, $definition->type->value)];
        }
        if ($labelNames !== null) {
            $expected = $definition->labelNames;
            sort($expected);
            $actual = $labelNames;
            sort($actual);
            if ($expected !== $actual) {
                return [sprintf('Metric "%s" is emitted with labels [%s] but declared with [%s].', $name, implode(', ', $labelNames), implode(', ', $definition->labelNames))];
            }
        }

        return [];
    }

    /** @return list<string>|null */
    private function constantKeys(Type $type): ?array
    {
        $arrays = $type->getConstantArrays();
        if (\count($arrays) !== 1) {
            return null;
        }
        $keys = [];
        foreach ($arrays[0]->getKeyTypes() as $key) {
            $values = $key->getConstantScalarValues();
            if (\count($values) !== 1 || !\is_string($values[0])) {
                return null;
            }
            $keys[] = $values[0];
        }

        return $keys;
    }

    /** @return array<string, MetricDefinition> */
    private function declared(): array
    {
        if ($this->declared !== null) {
            return $this->declared;
        }

        $definitions = $this->definitions ?? KnownMetricDefinitionProviders::installedDefinitions();
        if ($this->definitions === null) {
            foreach ($this->configFiles as $file) {
                $config = new VortosMetricsConfig();
                (require $file)($config);
                foreach ($config->toArray()['metric_definitions'] ?? [] as $definition) {
                    $definitions[] = $definition;
                }
            }
        }

        $this->declared = [];
        foreach ($definitions as $definition) {
            $this->declared[$definition->name] ??= $definition;
        }

        return $this->declared;
    }

    private function error(string $message): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('vortos.metricNotDeclared')->build();
    }
}
