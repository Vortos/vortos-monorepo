<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\DependencyInjection;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Vortos\Persistence\Transaction\UnitOfWorkInterface;
use Vortos\PersistenceDbal\Connection\ConnectionFactory;
use Vortos\PersistenceDbal\Connection\ResilientConnection;
use Vortos\PersistenceDbal\Health\DatabaseHealthCheck;
use Vortos\PersistenceDbal\Logging\LoggingDbalMiddleware;
use Vortos\PersistenceDbal\Schema\FrameworkPrefix;
use Vortos\PersistenceDbal\Tracing\TracingDbalMiddleware;
use Vortos\PersistenceDbal\Transaction\UnitOfWork;
use Vortos\Tracing\Contract\TracingInterface;

/**
 * Wires DBAL-specific services.
 *
 * Reads the write DSN from the vortos.persistence.write_dsn parameter
 * set by PersistenceExtension — which must be loaded first.
 *
 * ## What this extension registers
 *
 *   Connection::class      — shared DBAL connection, built via ConnectionFactory::fromDsn()
 *   UnitOfWork::class      — transaction boundary, injected with Connection
 *   UnitOfWorkInterface    — aliased to UnitOfWork::class
 *
 * ## Why Connection must be shared
 *
 * Connection::class is registered with setShared(true) (the DBAL default, explicit here).
 * OutboxWriter, DeadLetterWriter, TransactionalMiddleware, and UnitOfWork
 * must ALL use the SAME Connection instance. If they used different instances,
 * each would have its own transaction — the outbox write and aggregate save
 * would be in separate transactions and could not be atomic.
 *
 * Never change this to setShared(false).
 *
 * ## Why Connection is public
 *
 * Connection::class is registered as public so that MessagingExtension
 * can reference it via new Reference(Connection::class). Without public,
 * cross-package references fail at compile time.
 */
final class DbalPersistenceExtension extends Extension
{
    public function getAlias(): string
    {
        return 'vortos_persistence_dbal';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $dsn  = (string) $container->getParameter('vortos.persistence.write_dsn');
        $mode = $container->hasParameter('vortos.persistence.framework_table_mode')
            ? $container->getParameter('vortos.persistence.framework_table_mode')
            : null;

        if ($mode === null || $mode === '') {
            throw new \RuntimeException(
                "Framework table mode is not configured.\n" .
                "Add the following to config/persistence.php:\n\n" .
                "    \$config->frameworkTableMode('schema');  // PostgreSQL — tables in the vortos schema\n" .
                "    \$config->frameworkTableMode('prefix');  // All other databases — vortos_ prefix\n\n" .
                "This must be set explicitly so every process (web workers, queue workers, CI, migrations)\n" .
                "compiles the container with the same table names regardless of environment variable availability."
            );
        }

        $container->setParameter('vortos.db.framework_table_prefix', FrameworkPrefix::fromMode((string) $mode));

        if (!$container->hasParameter('vortos.persistence.slow_query_threshold_ms')) {
            $container->setParameter('vortos.persistence.slow_query_threshold_ms', 100);
        }

        // TracingDbalMiddleware — wraps every DBAL query in a span.
        // TracingInterface is always registered (defaults to NoOpTracer).
        $container->register(TracingDbalMiddleware::class, TracingDbalMiddleware::class)
            ->setArgument('$tracer', new Reference(TracingInterface::class))
            ->setShared(true)
            ->setPublic(false);

        // LoggingDbalMiddleware — logs slow queries and errors.
        // LoggerInterface is always available in Symfony.
        $container->register(LoggingDbalMiddleware::class, LoggingDbalMiddleware::class)
            ->setArgument('$logger', new Reference(LoggerInterface::class))
            ->setArgument('$slowQueryThresholdMs', '%vortos.persistence.slow_query_threshold_ms%')
            ->setShared(true)
            ->setPublic(false);

        // Records every place a tenant table is used with no tenant scope decided (off unless
        // VORTOS_TENANCY_AUDIT_UNSCOPED): the list that making row-level security fail closed needs.
        // TenantContext belongs to vortos-tenant; without it nothing is recorded.
        $container->setParameter('vortos.tenancy.audit_unscoped_default', false);
        $container->register(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessRecorder::class, \Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessRecorder::class)
            ->setArgument('$tenantContext', new Reference(\Vortos\Tenant\TenantContext::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$logger', new Reference(LoggerInterface::class))
            ->setArgument('$enabled', '%env(bool:default:vortos.tenancy.audit_unscoped_default:VORTOS_TENANCY_AUDIT_UNSCOPED)%')
            ->setArgument('$listeners', new \Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessListener::TAG))
            ->setShared(true)
            // Public so a suite that drives requests through the kernel can read what was recorded.
            ->setPublic(true);
        $container->register(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessMiddleware::class, \Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessMiddleware::class)
            ->setArgument('$recorder', new Reference(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessRecorder::class))
            ->setShared(true)
            ->setPublic(false);
        $container->register(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedAccessEntryListener::class, \Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedAccessEntryListener::class)
            ->setArgument('$recorder', new Reference(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessRecorder::class))
            ->addTag(\Vortos\Foundation\DependencyInjection\Compiler\ConsoleEventDispatcherPass::TAG)
            ->setShared(true)
            ->setPublic(false);

        // Every session's tenant settings follow the TenantContext before each statement, so row-level
        // security judges a statement by the scope it runs in (Tenant\Scope\TenantScopeMiddleware).
        $container->register(\Vortos\PersistenceDbal\Tenant\Scope\TenantScopeMiddleware::class, \Vortos\PersistenceDbal\Tenant\Scope\TenantScopeMiddleware::class)
            ->setArgument('$tenantContext', new Reference(\Vortos\Tenant\TenantContext::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setShared(true)
            ->setPublic(false);
        // A console process rests in system scope: it is the operator's, not a tenant's.
        $container->register(\Vortos\PersistenceDbal\Tenant\Scope\ConsoleProcessScopeListener::class, \Vortos\PersistenceDbal\Tenant\Scope\ConsoleProcessScopeListener::class)
            ->setArgument('$tenantContext', new Reference(\Vortos\Tenant\TenantContext::class))
            ->addTag(\Vortos\Foundation\DependencyInjection\Compiler\ConsoleEventDispatcherPass::TAG)
            ->setShared(true)
            ->setPublic(false);

        // DBAL Configuration with tracing and logging middleware attached. The tenant scope comes
        // first, innermost: its own set_config goes straight to the driver, untraced and unlogged.
        $container->register(Configuration::class, Configuration::class)
            ->addMethodCall('setMiddlewares', [[
                new Reference(\Vortos\PersistenceDbal\Tenant\Scope\TenantScopeMiddleware::class),
                new Reference(TracingDbalMiddleware::class),
                new Reference(LoggingDbalMiddleware::class),
                new Reference(\Vortos\PersistenceDbal\Tenant\UnscopedAccess\UnscopedTenantAccessMiddleware::class),
            ]])
            ->setShared(true)
            ->setPublic(false);

        // ResilientConnection: pings a socket that sat idle before reusing it and retires it at a
        // request/message boundary once old, so a database restart costs no request an error.
        $container->register(Connection::class, ResilientConnection::class)
            ->setFactory([ConnectionFactory::class, 'fromDsn'])
            ->setArguments([$dsn, new Reference(Configuration::class)])
            ->setShared(true)
            ->setPublic(true)
            ->setLazy(true);

        $container->register(UnitOfWork::class, UnitOfWork::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);

        // Tenant RLS binding is wired by TenantBindingCompilerPass
        // (DbalPersistencePackage::build), not here: a has(TenantContext::class)
        // check inside load() runs against the per-extension merge container, where
        // TenantContext (owned by vortos-tenant) is never present.

        $container->setAlias(UnitOfWorkInterface::class, UnitOfWork::class)
            ->setPublic(false);

        $container->register(DatabaseHealthCheck::class, DatabaseHealthCheck::class)
            ->setArgument('$connection', new Reference(Connection::class))
            ->setPublic(false);
    }
}
