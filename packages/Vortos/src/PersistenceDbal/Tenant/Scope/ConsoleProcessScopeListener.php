<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\Scope;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Vortos\Tenant\TenantContext;

/**
 * A console process is the operator's: migrations, the scheduler, backups, the message consumers.
 * Declared at its entry point, before the command runs, so its resting scope is system rather than
 * nothing decided, and row-level security that refuses an undecided session leaves it working.
 * A command acting for one tenant still says so with {@see TenantContext::runAs()}.
 *
 * Only for console processes: an HTTP request serves tenants, and there "no tenant" stays undecided.
 */
final class ConsoleProcessScopeListener implements EventSubscriberInterface
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public static function getSubscribedEvents(): array
    {
        // Ahead of every other console listener: whatever they read is already in the process's scope.
        return [ConsoleEvents::COMMAND => ['onCommand', 1024]];
    }

    public function onCommand(): void
    {
        $this->tenantContext->useSystemScopeByDefault();
    }
}
