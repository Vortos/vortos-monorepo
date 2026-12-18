<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\UnscopedAccess;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Vortos\Http\Attribute\AsMiddleware;
use Vortos\Http\Contract\MiddlewareInterface;
use Vortos\Http\MiddlewareOrder;
use Vortos\Http\Request;

/**
 * Names the entry point for {@see UnscopedTenantAccessRecorder}: the HTTP method and path (ids folded to
 * {id}, so one route is one entry), or the console command with its arguments (vortos:consume <topics>,
 * a scheduled command, a supervised loop).
 */
#[AsMiddleware(order: MiddlewareOrder::OUTERMOST)]
final class UnscopedAccessEntryListener implements MiddlewareInterface, EventSubscriberInterface
{
    private const ID = '/(?<=\/)(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9]+|[A-Za-z0-9_-]{20,})(?=\/|$)/i';

    public function __construct(private readonly UnscopedTenantAccessRecorder $recorder) {}

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onCommand'];
    }

    public function handle(Request $request, \Closure $next): Response
    {
        if ($this->recorder->enabled()) {
            $this->recorder->enter($request->getMethod() . ' ' . (string) preg_replace(self::ID, '{id}', $request->getPathInfo()));
        }

        try {
            return $next($request);
        } finally {
            $this->recorder->enter('unknown');
        }
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (!$this->recorder->enabled()) {
            return;
        }

        $input = $event->getInput();
        $name = $event->getCommand()?->getName() ?? 'console';
        $arguments = array_filter(
            array_map(static fn (mixed $v): string => \is_array($v) ? implode(' ', array_map('strval', $v)) : (string) $v, $input->getArguments()),
            static fn (string $v): bool => $v !== '' && $v !== $name,
        );

        $this->recorder->enter(trim('console ' . $name . ' ' . implode(' ', $arguments)));
    }
}
