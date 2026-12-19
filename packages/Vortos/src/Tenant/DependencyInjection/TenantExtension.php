<?php

declare(strict_types=1);

namespace Vortos\Tenant\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Vortos\Tenant\TenantContext;

/**
 * Registers the ambient {@see TenantContext}.
 *
 * It is a single shared, public service so the auth middleware can populate it
 * and the persistence layer can read it. It implements ResetInterface, so
 * ResettableServicesPass clears it at the end of every request automatically.
 */
final class TenantExtension extends Extension
{
    public function getAlias(): string
    {
        return 'vortos_tenant';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->register(TenantContext::class, TenantContext::class)
            ->setShared(true)
            ->setPublic(true);

        // What every tenant policy gives an undecided session; read by whatever installs one.
        $container->setParameter('vortos.tenant.undecided', $this->loadConfig($container)['undecided']);
    }

    /** @return array{undecided: string} */
    private function loadConfig(ContainerBuilder $container): array
    {
        $config = new VortosTenantConfig();

        if ($container->hasParameter('kernel.project_dir')) {
            $projectDir = (string) $container->getParameter('kernel.project_dir');
            $env        = $container->hasParameter('kernel.env') ? (string) $container->getParameter('kernel.env') : 'prod';

            foreach (["{$projectDir}/config/tenant.php", "{$projectDir}/config/{$env}/tenant.php"] as $file) {
                if (is_file($file)) {
                    $loaded = require $file;
                    if ($loaded instanceof \Closure) {
                        $loaded($config);
                    }
                }
            }
        }

        return $config->toArray();
    }
}
