<?php

declare(strict_types=1);

namespace Vortos\Tenant\DependencyInjection;

use Vortos\Tenant\Rls\UndecidedScope;

/**
 * config/tenant.php:
 *
 *     return static function (VortosTenantConfig $config): void {
 *         $config->undecided(UndecidedScope::Allow);
 *     };
 */
final class VortosTenantConfig
{
    private UndecidedScope $undecided = UndecidedScope::Allow;

    /** What every tenant policy gives a session whose scope nobody decided. {@see UndecidedScope} */
    public function undecided(UndecidedScope $undecided): static
    {
        $this->undecided = $undecided;

        return $this;
    }

    /** @return array{undecided: string} */
    public function toArray(): array
    {
        return ['undecided' => $this->undecided->value];
    }
}
