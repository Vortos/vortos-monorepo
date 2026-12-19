<?php

declare(strict_types=1);

namespace Vortos\Foundation\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Vortos\Foundation\DependencyInjection\Compiler\ConsoleEventDispatcherPass;

final class ConsoleEventDispatcherPassTest extends TestCase
{
    protected function setUp(): void
    {
        ConsoleFixtureSubscriber::$built = 0;
        ConsoleFixtureSubscriber::$commands = [];
    }

    public function test_console_subscribers_run_around_a_command(): void
    {
        $container = $this->container(ConsoleFixtureSubscriber::class);
        $container->compile();

        /** @var Application $application */
        $application = $container->get(Application::class);
        self::assertSame(0, ConsoleFixtureSubscriber::$built, 'building the application builds no subscriber');

        $application->setAutoExit(false);
        $application->addCommand(new class ('fixture:run') extends Command {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return self::SUCCESS;
            }
        });
        $application->run(new ArrayInput(['command' => 'fixture:run']), new BufferedOutput());

        self::assertSame(['fixture:run'], ConsoleFixtureSubscriber::$commands);
    }

    public function test_signals_stay_with_the_commands(): void
    {
        $container = $this->container(ConsoleFixtureSubscriber::class);
        $container->compile();

        $calls = array_column($container->getDefinition(Application::class)->getMethodCalls(), 1, 0);
        self::assertArrayHasKey('setDispatcher', $calls);
        self::assertSame([], $calls['setSignalsToDispatchEvent'], 'no signal is taken from the commands');
    }

    public function test_no_dispatcher_without_a_console_subscriber(): void
    {
        $container = $this->container(HttpOnlyFixtureSubscriber::class);
        (new ConsoleEventDispatcherPass())->process($container);

        self::assertFalse($container->hasDefinition(ConsoleEventDispatcherPass::DISPATCHER_ID));
        self::assertSame([], $container->getDefinition(Application::class)->getMethodCalls());
    }

    public function test_a_kernel_subscriber_is_not_switched_on_by_itself(): void
    {
        $container = new ContainerBuilder();
        $container->register(Application::class, Application::class)->setPublic(true);
        $container->register(ConsoleFixtureSubscriber::class, ConsoleFixtureSubscriber::class)->addTag('kernel.event_subscriber');
        (new ConsoleEventDispatcherPass())->process($container);

        self::assertFalse($container->hasDefinition(ConsoleEventDispatcherPass::DISPATCHER_ID));
    }

    public function test_a_tagged_service_that_is_no_subscriber_is_refused(): void
    {
        $container = new ContainerBuilder();
        $container->register(Application::class, Application::class)->setPublic(true);
        $container->register('not_a_subscriber', \stdClass::class)->addTag(ConsoleEventDispatcherPass::TAG);

        $this->expectException(\LogicException::class);
        (new ConsoleEventDispatcherPass())->process($container);
    }

    private function container(string $subscriber): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(Application::class, Application::class)->setPublic(true);
        $container->register($subscriber, $subscriber)->addTag(ConsoleEventDispatcherPass::TAG)->setPublic(false);
        $container->addCompilerPass(new ConsoleEventDispatcherPass());

        return $container;
    }
}

/** @internal */
final class ConsoleFixtureSubscriber implements EventSubscriberInterface
{
    public static int $built = 0;

    /** @var list<string> */
    public static array $commands = [];

    public function __construct()
    {
        self::$built++;
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => ['onCommand', 10], KernelEvents::REQUEST => 'onRequest'];
    }

    public function onCommand(\Symfony\Component\Console\Event\ConsoleCommandEvent $event): void
    {
        self::$commands[] = (string) $event->getCommand()?->getName();
    }

    public function onRequest(): void {}
}

/** @internal */
final class HttpOnlyFixtureSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => 'onRequest'];
    }

    public function onRequest(): void {}
}
