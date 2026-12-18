<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\DR;

use PHPUnit\Framework\TestCase;
use Vortos\Backup\DR\GovernedRoleSettings;
use Vortos\Persistence\Access\DatabaseRoleModel;
use Vortos\Persistence\Access\DatabaseRoleName;
use Vortos\Persistence\Access\DeclaredDatabaseRoles;

final class GovernedRoleSettingsTest extends TestCase
{
    public function test_the_inspect_role_settings_are_governed_under_its_declared_name(): void
    {
        $model = new DatabaseRoleModel(
            database: 'app',
            schemas: ['public'],
            bootstrapSuperuser: new DatabaseRoleName('app'),
            owner: new DatabaseRoleName('app_owner'),
            runtime: new DatabaseRoleName('app_runtime'),
            backup: null,
            backupWritableModules: [],
            inspect: new DatabaseRoleName('app_inspect'),
        );

        self::assertSame(
            ['app_inspect' => ['default_transaction_read_only', 'idle_in_transaction_session_timeout', 'lock_timeout', 'statement_timeout']],
            (new GovernedRoleSettings(new DeclaredDatabaseRoles($model->toArray())))->byRole(),
        );
    }

    public function test_nothing_is_governed_without_a_declared_model(): void
    {
        self::assertSame([], (new GovernedRoleSettings(null))->byRole());
        self::assertSame([], (new GovernedRoleSettings(new DeclaredDatabaseRoles(null)))->byRole());
    }
}
