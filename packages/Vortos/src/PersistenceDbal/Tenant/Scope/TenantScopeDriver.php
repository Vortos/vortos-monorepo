<?php

declare(strict_types=1);

namespace Vortos\PersistenceDbal\Tenant\Scope;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Vortos\Tenant\TenantContext;

/** @internal {@see TenantScopeMiddleware} */
final class TenantScopeDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly TenantContext $tenantContext)
    {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): DriverConnection
    {
        return new TenantScopeConnection(parent::connect($params), $this->tenantContext);
    }
}
