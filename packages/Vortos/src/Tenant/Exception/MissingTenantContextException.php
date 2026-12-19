<?php

declare(strict_types=1);

namespace Vortos\Tenant\Exception;

use Vortos\Domain\Error\HttpStatus;

/**
 * Thrown when tenant-scoped work is attempted with no tenant in context and no
 * explicit system-scope override.
 *
 * This is a fail-closed guard: a tenant-scoped repository must never fall back
 * to "see/affect everything" just because the caller forgot to establish a
 * tenant. Either a tenant is set (normal request) or the caller opts into
 * {@see \Vortos\Tenant\TenantContext::runAsSystem()} deliberately.
 *
 * Over HTTP it is a refusal, not an outage: a session with no organisation (a new account that
 * belongs to none yet) asked for an organisation's data. 403, logged as an error; at 500 every such
 * request paged as CRITICAL. The message is the caller's, so it names no class; which store or
 * operation refused is in {@see self::$what} and the stack trace.
 *
 * For a developer meeting it in a job or command: establish a tenant (TenantContext::runAs()), or
 * declare the cross-tenant work with TenantContext::runAsSystem().
 */
#[HttpStatus(403)]
final class MissingTenantContextException extends \RuntimeException
{
    private function __construct(public readonly string $what)
    {
        parent::__construct('This needs an organisation, and none is selected for this session.');
    }

    public static function forScopedAccess(string $what): self
    {
        return new self($what);
    }
}
