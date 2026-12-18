<?php

declare(strict_types=1);

namespace Vortos\Backup\DR;

use Vortos\Migration\Access\DatabaseRoleKind;
use Vortos\Persistence\Access\DeclaredDatabaseRoles;

/**
 * The role-wide settings config/persistence.php's database role model declares (today: the inspect role's read-only
 * and timeout settings), so the drift inspector can tell the declaration from a hand change. Registered only when
 * the persistence and migration packages are installed; without them nothing is governed and every catalog setting
 * stays drift.
 */
final class GovernedRoleSettings
{
    public function __construct(private readonly ?DeclaredDatabaseRoles $declared) {}

    /** @return array<string, list<string>> role name => setting names */
    public function byRole(): array
    {
        $model = $this->declared?->model();
        if ($model === null) {
            return [];
        }

        $governed = [];
        foreach (DatabaseRoleKind::cases() as $kind) {
            $role = $kind->roleIn($model);
            if ($role !== null && $kind->settings() !== []) {
                $governed[$role->value] = array_keys($kind->settings());
            }
        }

        return $governed;
    }
}
