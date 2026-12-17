<?php

declare(strict_types=1);

use Doctrine\DBAL\Schema\Schema;
use Vortos\Migration\Schema\AbstractModuleSchemaProvider;

return new class extends AbstractModuleSchemaProvider {
    public function module(): string
    {
        return 'Backup';
    }

    public function id(): string
    {
        return 'backup.run_failure';
    }

    public function description(): string
    {
        return 'Keep the reason for each failed backup-lifecycle attempt (logs are kept for days, this for a set window)';
    }

    public function define(Schema $schema): void
    {
        if ($schema->hasTable($this->t('backup_run_failure'))) {
            return;
        }

        $table = $schema->createTable($this->t('backup_run_failure'));
        $table->addColumn('id',         'string',             ['length' => 64, 'notnull' => true]);
        $table->addColumn('schedule',   'string',             ['length' => 96, 'notnull' => true]);
        $table->addColumn('type',       'string',             ['length' => 32, 'notnull' => true]);
        $table->addColumn('repository', 'string',             ['length' => 16, 'notnull' => true]);
        $table->addColumn('occurrence', 'datetime_immutable', ['notnull' => false]);
        $table->addColumn('attempt',    'integer',            ['notnull' => true]);
        $table->addColumn('gave_up',    'boolean',            ['notnull' => true]);
        $table->addColumn('error',      'text',               ['notnull' => true]);
        $table->addColumn('failed_at',  'datetime_immutable', ['notnull' => true]);

        $table->setPrimaryKey(['id']);
        // Read newest-first and pruned by age: both walk failed_at.
        $table->addIndex(['failed_at'], 'idx_backup_run_failure_failed_at');
    }
};
