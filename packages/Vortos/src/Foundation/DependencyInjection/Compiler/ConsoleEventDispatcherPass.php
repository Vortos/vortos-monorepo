<?php

declare(strict_types=1);

namespace Vortos\Foundation\DependencyInjection\Compiler;

use Symfony\Component\Console\Application;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Gives the console {@see Application} an event dispatcher carrying every `kernel.event_subscriber`
 * that subscribes to a console event (`console.command`, `console.terminate`, `console.error`).
 *
 * Without one, Symfony never dispatches console events, so a subscriber written for them is dead
 * code that compiles, passes its unit test and does nothing: the entry point of every console
 * process (the consumers among them) went unrecorded, and nothing could declare what a console
 * process is before its command runs.
 *
 * The dispatcher is the console's own, not the HTTP kernel's, and its listeners are LAZY (service
 * closures): building the Application instantiates no subscriber, so a deploy command still boots
 * without infrastructure ({@see ConsoleCommandPass}); a subscriber is built only when its event fires.
 *
 * Signals stay with the commands. Given a dispatcher, Symfony by default takes over SIGINT, SIGTERM,
 * SIGUSR1 and SIGUSR2 and exits the process once they are dispatched, which would cut a consumer's
 * graceful drain short (it handles SIGTERM itself). setSignalsToDispatchEvent() with none keeps that.
 */
final class ConsoleEventDispatcherPass implements CompilerPassInterface
{
    public const DISPATCHER_ID = 'vortos.console.event_dispatcher';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(Application::class) || !class_exists(EventDispatcher::class)) {
            return;
        }

        $dispatcher = new Definition(EventDispatcher::class);
        $dispatcher->setPublic(false);
        $listeners = 0;

        foreach (array_keys($container->findTaggedServiceIds('kernel.event_subscriber')) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            if (!\is_string($class) || !class_exists($class) || !is_subclass_of($class, EventSubscriberInterface::class)) {
                continue;
            }

            foreach ($class::getSubscribedEvents() as $event => $params) {
                if (!str_starts_with($event, 'console.')) {
                    continue;
                }

                foreach (self::listeners($params) as [$method, $priority]) {
                    $dispatcher->addMethodCall('addListener', [
                        $event,
                        [new ServiceClosureArgument(new Reference($id)), $method],
                        $priority,
                    ]);
                    $listeners++;
                }
            }
        }

        if ($listeners === 0) {
            return;
        }

        $container->setDefinition(self::DISPATCHER_ID, $dispatcher);
        $container->findDefinition(Application::class)
            ->addMethodCall('setDispatcher', [new Reference(self::DISPATCHER_ID)])
            ->addMethodCall('setSignalsToDispatchEvent', []);
    }

    /**
     * The three shapes getSubscribedEvents() allows: 'method', ['method', priority], [['method', priority], ...].
     *
     * @param string|array<mixed> $params
     * @return list<array{string, int}>
     */
    private static function listeners(string|array $params): array
    {
        if (\is_string($params)) {
            return [[$params, 0]];
        }

        if (\is_string($params[0] ?? null)) {
            return [[$params[0], (int) ($params[1] ?? 0)]];
        }

        $out = [];
        foreach ($params as $listener) {
            if (\is_array($listener) && \is_string($listener[0] ?? null)) {
                $out[] = [$listener[0], (int) ($listener[1] ?? 0)];
            }
        }

        return $out;
    }
}
