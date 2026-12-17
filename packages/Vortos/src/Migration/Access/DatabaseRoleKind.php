<?php

declare(strict_types=1);

namespace Vortos\Migration\Access;

use Vortos\Persistence\Access\DatabaseRoleModel;
use Vortos\Persistence\Access\DatabaseRoleName;

/** The audiences of {@see DatabaseRoleModel}, each with the exact role attributes it must hold. */
enum DatabaseRoleKind: string
{
    case Bootstrap = 'bootstrap';
    case Owner = 'owner';
    case Runtime = 'runtime';
    case Backup = 'backup';
    case Inspect = 'inspect';

    public function roleIn(DatabaseRoleModel $model): ?DatabaseRoleName
    {
        return match ($this) {
            self::Bootstrap => $model->bootstrapSuperuser,
            self::Owner => $model->owner,
            self::Runtime => $model->runtime,
            self::Backup => $model->backup,
            self::Inspect => $model->inspect,
        };
    }

    /**
     * The attributes this audience must hold, as pg_roles columns. The bootstrap role is held only to SUPERUSER:
     * it is the break-glass account, and whether it may log in is governed by who can reach the local socket.
     *
     * @return array<string, bool>
     */
    public function attributes(DatabaseRoleModel $model): array
    {
        return match ($this) {
            self::Bootstrap => ['superuser' => true],
            self::Owner, self::Runtime, self::Inspect => ['superuser' => false, 'replication' => false, 'createrole' => false, 'createdb' => false, 'bypassrls' => false, 'login' => true],
            // BYPASSRLS because pg_dump refuses a table whose policies would filter its rows (measured on 18:
            // "query would be affected by row-level security policy") — a dump that silently omitted another
            // tenant's rows would be worse. REPLICATION only while the backup node takes pg_basebackup copies: an
            // application whose physical backups run inside the database server (pgBackRest) declares it off.
            self::Backup => ['superuser' => false, 'replication' => $model->backupReplication, 'createrole' => false, 'createdb' => false, 'bypassrls' => true, 'login' => true],
        };
    }

    /**
     * Predefined roles this audience is a member of — exactly these, no more.
     *
     * Backup: pg_read_all_data (dump every table without per-table grants), pg_read_all_settings (the RC-5
     * config-drift probe), pg_monitor (archiver status, other sessions), pg_checkpoint (the RC-10 waker).
     *
     * Inspect: pg_read_all_data (SELECT on every table and USAGE on every schema, now and after every migration,
     * with no per-table grant to drift) and pg_read_all_stats (what other sessions are running and waiting on).
     * Not BYPASSRLS: a session that binds no tenant already sees every tenant's rows, and one that binds a tenant
     * should see what the application would.
     *
     * @return list<string>
     */
    public function memberships(): array
    {
        return match ($this) {
            self::Backup => ['pg_checkpoint', 'pg_monitor', 'pg_read_all_data', 'pg_read_all_settings'],
            self::Inspect => ['pg_read_all_data', 'pg_read_all_stats'],
            self::Bootstrap, self::Owner, self::Runtime => [],
        };
    }

    /**
     * Settings this audience's sessions start with (ALTER ROLE … SET), exactly these; empty means the role's settings
     * are not governed.
     *
     * Inspect: every transaction read-only, as a second wall behind holding no write privilege; and short limits,
     * because a person's query on the live database must never become the thing the application waits on — a
     * SELECT holds a lock that blocks a migration's ALTER, and a forgotten open transaction holds it indefinitely.
     *
     * @return array<string, string> setting => value as pg_roles.rolconfig stores it
     */
    public function settings(): array
    {
        return match ($this) {
            self::Inspect => [
                'default_transaction_read_only' => 'on',
                'idle_in_transaction_session_timeout' => '1min',
                'lock_timeout' => '2s',
                'statement_timeout' => '1min',
            ],
            self::Bootstrap, self::Owner, self::Runtime, self::Backup => [],
        };
    }

    /** @return array<string, list<string>> the attribute keyword pairs for ALTER ROLE, in pg_roles column order */
    public static function keywords(): array
    {
        return [
            'superuser' => ['SUPERUSER', 'NOSUPERUSER'],
            'replication' => ['REPLICATION', 'NOREPLICATION'],
            'createrole' => ['CREATEROLE', 'NOCREATEROLE'],
            'createdb' => ['CREATEDB', 'NOCREATEDB'],
            'bypassrls' => ['BYPASSRLS', 'NOBYPASSRLS'],
            'login' => ['LOGIN', 'NOLOGIN'],
        ];
    }
}
