<?php

/*
|--------------------------------------------------------------------------
| The nightly database backup (D97)
|--------------------------------------------------------------------------
|
| Where it goes, its password and how many days a copy is kept are entered in
| Admin → Backups, never here.
|
*/

return [

    // The first try each night, in the app's own timezone, and the last. It is
    // tried again every hour between them until one succeeds.
    'first_hour' => 3,
    'last_hour' => 6,

    // Staff are told when the newest good copy is older than this.
    'late_after_hours' => 26,

    // The newest copies are never deleted for being old, so backups that stop
    // working do not leave the bucket empty.
    'always_keep' => 3,

    'keep_days' => ['default' => 30, 'min' => 7, 'max' => 365],

    // Whether the practice restore (backup:restore-test) also puts the copy into
    // a temporary database, or only opens and reads it.
    'restore_into_database' => (bool) env('BACKUP_RESTORE_INTO_DATABASE', true),

    // Longest a dump, or reading it back, may take.
    'timeout_seconds' => 3600,

];
