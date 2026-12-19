<?php

declare(strict_types=1);

namespace Vortos\Tenant\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vortos\Tenant\DependencyInjection\TenantExtension;
use Vortos\Tenant\Rls\UndecidedScope;

final class UndecidedScopeTest extends TestCase
{
    public function test_allow_lets_an_unbound_session_through(): void
    {
        self::assertSame(
            "(COALESCE(current_setting('app.current_tenant', true), '') = '' OR org_id::text = current_setting('app.current_tenant', true))",
            UndecidedScope::Allow->predicate('org_id'),
        );
    }

    public function test_refuse_lets_only_system_scope_cross_tenants(): void
    {
        self::assertSame(
            "(current_setting('app.tenant_scope', true) = 'system' OR (current_setting('app.tenant_scope', true) = 'tenant' AND org_id::text = current_setting('app.current_tenant', true)))",
            UndecidedScope::Refuse->predicate('org_id'),
        );
    }

    public function test_a_column_name_is_never_spliced_in_unchecked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UndecidedScope::Refuse->predicate('org_id) OR (true');
    }

    public function test_the_setting_defaults_to_allow_and_is_read_from_config_tenant(): void
    {
        $container = new ContainerBuilder();
        (new TenantExtension())->load([], $container);
        self::assertSame('allow', $container->getParameter('vortos.tenant.undecided'));

        $dir = sys_get_temp_dir() . '/vortos-tenant-' . bin2hex(random_bytes(4));
        mkdir($dir . '/config', 0700, true);
        file_put_contents($dir . '/config/tenant.php', '<?php return static function (\Vortos\Tenant\DependencyInjection\VortosTenantConfig $c): void { $c->undecided(\Vortos\Tenant\Rls\UndecidedScope::Refuse); };');

        try {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $dir);
            (new TenantExtension())->load([], $container);
            self::assertSame('refuse', $container->getParameter('vortos.tenant.undecided'));
        } finally {
            unlink($dir . '/config/tenant.php');
            rmdir($dir . '/config');
            rmdir($dir);
        }
    }
}
