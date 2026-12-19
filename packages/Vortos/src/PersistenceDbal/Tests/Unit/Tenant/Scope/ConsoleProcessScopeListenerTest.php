<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tests\Unit\Tenant\Scope;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ConsoleEvents;
use Vortos\PersistenceDbal\Tenant\Scope\ConsoleProcessScopeListener;
use Vortos\Tenant\TenantContext;

final class ConsoleProcessScopeListenerTest extends TestCase
{
    public function test_a_console_process_rests_in_system_scope_before_its_command_runs(): void
    {
        $context = new TenantContext();
        $listener = new ConsoleProcessScopeListener($context);

        self::assertArrayHasKey(ConsoleEvents::COMMAND, ConsoleProcessScopeListener::getSubscribedEvents());
        $listener->onCommand();

        self::assertSame(TenantContext::SYSTEM, $context->scopingDecision());
        $context->reset();
        self::assertSame(TenantContext::SYSTEM, $context->scopingDecision(), 'still system after a consumer resets between messages');
    }
}
