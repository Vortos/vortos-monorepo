<?php

declare(strict_types=1);

namespace Vortos\Tenant\Tests;

use PHPUnit\Framework\TestCase;
use Vortos\Tenant\Exception\MissingTenantContextException;
use Vortos\Tenant\TenantContext;

final class TenantContextTest extends TestCase
{
    public function test_starts_empty(): void
    {
        $ctx = new TenantContext();

        $this->assertNull($ctx->tenantId());
        $this->assertFalse($ctx->hasTenant());
        $this->assertFalse($ctx->isSystem());
        $this->assertNull($ctx->scopingDecision());
    }

    public function test_set_and_read_tenant(): void
    {
        $ctx = new TenantContext();
        $ctx->set('acme');

        $this->assertSame('acme', $ctx->tenantId());
        $this->assertTrue($ctx->hasTenant());
        $this->assertSame('acme', $ctx->requireTenantId());
        $this->assertSame('acme', $ctx->scopingDecision());
    }

    public function test_set_rejects_empty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TenantContext())->set('');
    }

    public function test_require_throws_when_empty(): void
    {
        $this->expectException(MissingTenantContextException::class);
        (new TenantContext())->requireTenantId();
    }

    public function test_reset_clears_state(): void
    {
        $ctx = new TenantContext();
        $ctx->set('acme');
        $ctx->reset();

        $this->assertFalse($ctx->hasTenant());
        $this->assertFalse($ctx->isSystem());
    }

    public function test_run_as_scopes_then_restores(): void
    {
        $ctx = new TenantContext();
        $ctx->set('outer');

        $seen = $ctx->runAs('inner', function () use ($ctx) {
            return $ctx->tenantId();
        });

        $this->assertSame('inner', $seen);
        $this->assertSame('outer', $ctx->tenantId(), 'previous tenant must be restored');
    }

    public function test_run_as_restores_even_on_exception(): void
    {
        $ctx = new TenantContext();
        $ctx->set('outer');

        try {
            $ctx->runAs('inner', function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame('outer', $ctx->tenantId());
    }

    public function test_run_as_system_bypasses_scoping_then_restores(): void
    {
        $ctx = new TenantContext();
        $ctx->set('acme');

        $decision = $ctx->runAsSystem(function () use ($ctx) {
            $this->assertTrue($ctx->isSystem());
            return $ctx->scopingDecision();
        });

        $this->assertSame(TenantContext::SYSTEM, $decision);
        $this->assertSame('acme', $ctx->tenantId(), 'tenant restored after system scope');
        $this->assertFalse($ctx->isSystem());
    }

    public function test_an_operator_process_rests_in_system_scope_between_units_of_work(): void
    {
        $ctx = new TenantContext();
        $this->assertNull($ctx->scopingDecision(), 'undecided until the process says what it is');

        $ctx->useSystemScopeByDefault();
        $this->assertSame(TenantContext::SYSTEM, $ctx->scopingDecision());

        $ctx->set('acme');
        $this->assertSame('acme', $ctx->scopingDecision(), 'a tenant set explicitly still wins');

        $ctx->reset();
        $this->assertSame(TenantContext::SYSTEM, $ctx->scopingDecision(), 'reset between messages returns to system, not to undecided');

        $inner = $ctx->runAs('acme', fn (): ?string => $ctx->scopingDecision());
        $this->assertSame('acme', $inner);
        $this->assertSame(TenantContext::SYSTEM, $ctx->scopingDecision());

        $ctx->clear();
        $this->assertSame(TenantContext::SYSTEM, $ctx->scopingDecision());
    }

    public function test_declaring_system_by_default_keeps_a_tenant_already_set(): void
    {
        $ctx = new TenantContext();
        $ctx->set('acme');
        $ctx->useSystemScopeByDefault();

        $this->assertSame('acme', $ctx->scopingDecision());
        $ctx->clear();
        $this->assertSame(TenantContext::SYSTEM, $ctx->scopingDecision());
    }

    public function test_a_request_process_stays_undecided_after_reset(): void
    {
        $ctx = new TenantContext();
        $ctx->set('acme');
        $ctx->reset();

        $this->assertNull($ctx->scopingDecision());
    }

    public function test_a_missing_tenant_is_a_403_whose_message_names_no_class(): void
    {
        $e = \Vortos\Tenant\Exception\MissingTenantContextException::forScopedAccess('App\\Some\\Store');
        $attrs = (new \ReflectionClass($e))->getAttributes(\Vortos\Domain\Error\HttpStatus::class);

        $this->assertSame(403, $attrs[0]->newInstance()->status);
        $this->assertStringNotContainsString('App\\', $e->getMessage());
        $this->assertSame('App\\Some\\Store', $e->what);
    }
}
