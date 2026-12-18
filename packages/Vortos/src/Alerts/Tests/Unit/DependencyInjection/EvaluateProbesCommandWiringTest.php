<?php

declare(strict_types=1);

namespace Vortos\Alerts\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vortos\Alerts\Console\EvaluateProbesCommand;
use Vortos\Alerts\DependencyInjection\AlertsExtension;

/**
 * The backup node's probe-alert loop must be a reachable console command.
 *
 * Console commands are collected from the `console.command` tag by a compiler pass that runs before the
 * health integration pass, so a command registered there is never collected. alpha-453 shipped exactly
 * that: `vortos:alerts:evaluate-probes` was "not defined", its supervised loop would have gone FATAL, and
 * the backup-owned rules would have stayed unjudged. Registered by the extension at load, it is tagged
 * before any pass runs.
 */
final class EvaluateProbesCommandWiringTest extends TestCase
{
    public function test_the_command_is_tagged_at_load_before_any_compiler_pass(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir() . '/vortos_alerts_test');
        $container->setParameter('kernel.env', 'test');
        (new AlertsExtension())->load([], $container);

        self::assertTrue($container->hasDefinition(EvaluateProbesCommand::class));
        $definition = $container->getDefinition(EvaluateProbesCommand::class);
        self::assertTrue($definition->hasTag('console.command'));
        self::assertTrue($definition->isPublic());
    }
}
