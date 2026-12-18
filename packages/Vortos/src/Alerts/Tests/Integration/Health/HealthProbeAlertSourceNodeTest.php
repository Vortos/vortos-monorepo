<?php

declare(strict_types=1);

namespace Vortos\Alerts\Tests\Integration\Health;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Vortos\Alerts\Integration\Health\HealthProbeAlertSource;
use Vortos\Alerts\Rule\AlertRule;
use Vortos\Alerts\Rule\AlertRuleEvaluator;
use Vortos\Alerts\Rule\AlertRuleKind;
use Vortos\Alerts\Rule\AlertRuleSet;
use Vortos\Alerts\Rule\Condition\NoCondition;
use Vortos\Alerts\Severity;
use Vortos\Alerts\Tests\Fixtures\FakeAlertDispatcher;
use Vortos\Health\Probe\HealthProbeRegistry;
use Vortos\Health\Probe\ProbeKind;
use Vortos\Health\Probe\ProbeResult;
use Vortos\Health\Tests\Fixtures\StubProbe;

/**
 * A probe only its owner can answer is judged by its owner. Pentest 2026-12-18: the application worker evaluated
 * every rule, read the backup node's probes as "not watched here" (Warn) and so could never fire them, while the
 * backup node, which saw pgBackRest and the configuration failing, evaluated nothing.
 */
final class HealthProbeAlertSourceNodeTest extends TestCase
{
    /** Both probes FAIL on whichever node is asked; only the owner may report it. */
    private function source(FakeAlertDispatcher $dispatcher, ?string $node = null): HealthProbeAlertSource
    {
        $probes = [
            'disk' => StubProbe::monitoring('disk')->withResult(ProbeResult::fail('disk', ProbeKind::Monitoring, 1.0, 'disk_full')),
            'pgbackrest-repository' => StubProbe::monitoring('pgbackrest-repository')
                ->withResult(ProbeResult::fail('pgbackrest-repository', ProbeKind::Monitoring, 1.0, 'pgbackrest_repository_failing')),
        ];
        $registry = new HealthProbeRegistry(new class ($probes) implements ContainerInterface {
            public function __construct(private array $probes) {}

            public function get(string $id): mixed
            {
                return $this->probes[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->probes[$id]);
            }
        });

        $rules = new AlertRuleSet([
            new AlertRule('disk', Severity::Critical, AlertRuleKind::HealthProbeFailing, new NoCondition(), labels: ['probe' => 'disk']),
            new AlertRule('pgbackrest-repository', Severity::Critical, AlertRuleKind::HealthProbeFailing, new NoCondition(),
                labels: ['probe' => 'pgbackrest-repository', 'node' => 'backup-scheduler']),
        ]);

        return $node === null
            ? new HealthProbeAlertSource($registry, $rules, new AlertRuleEvaluator(), $dispatcher)
            : new HealthProbeAlertSource($registry, $rules, new AlertRuleEvaluator(), $dispatcher, node: $node);
    }

    /** @return list<string> */
    private static function ruleIds(FakeAlertDispatcher $dispatcher): array
    {
        return array_map(static fn ($e): string => $e->ruleId, $dispatcher->dispatched());
    }

    public function test_the_application_judges_only_unlabelled_rules(): void
    {
        $dispatcher = new FakeAlertDispatcher();
        $this->source($dispatcher)->tick('prod', new DateTimeImmutable());

        self::assertSame(['disk'], self::ruleIds($dispatcher));
    }

    public function test_the_owning_node_judges_only_its_own_rules(): void
    {
        $dispatcher = new FakeAlertDispatcher();
        $this->source($dispatcher, 'backup-scheduler')->tick('prod', new DateTimeImmutable());

        self::assertSame(['pgbackrest-repository'], self::ruleIds($dispatcher));
    }

    public function test_a_rule_belongs_to_the_application_unless_it_names_a_node(): void
    {
        self::assertSame('app', HealthProbeAlertSource::nodeOf(new AlertRule('x', Severity::Info, AlertRuleKind::HealthProbeFailing, new NoCondition())));
        self::assertSame('backup-scheduler', HealthProbeAlertSource::nodeOf(
            new AlertRule('x', Severity::Info, AlertRuleKind::HealthProbeFailing, new NoCondition(), labels: ['node' => 'backup-scheduler']),
        ));
    }
}
