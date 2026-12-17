<?php

declare(strict_types=1);

namespace Vortos\Backup\PgBackRest;

/**
 * How much of a repository one scheduled verify reads.
 *
 * Verify re-reads every byte it checks, so its cost is a download of that much. For a repository whose
 * reads are free (the primary on R2) the whole repository is the right answer. For one whose provider
 * meters or caps reads — the off-site copy on B2 has a daily download cap, and a whole-repository verify
 * there ran six hours and tripped it on 2026-12-17 — the newest backup is: `--set=<label>` checks that
 * backup, the backups it references, and the WAL that makes it consistent, so the cost is about one full
 * backup however many weeks the repository holds. The rest of that copy's chain is proved by its restore
 * drill, which replays it.
 */
enum PgBackRestVerifyScope: string
{
    /** Every backup and every WAL file in the repository. */
    case Repository = 'repository';

    /** The newest backup (with what it references) and the WAL that makes it consistent. */
    case NewestBackup = 'newest-backup';
}
