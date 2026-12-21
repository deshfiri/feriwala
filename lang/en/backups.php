<?php

/*
 * Admin → Backups: the nightly copy of the database (D97).
 */

return [
    'title' => 'Backups',
    'description' => 'A locked copy of the database, made every night and kept in a bucket of its own.',
    'back_up_now' => 'Back up now',
    'under_way' => 'Backing up…',
    'turn_on' => 'Turn on',
    'turn_off' => 'Turn off',
    'turn_off_confirm' => 'Turn off the nightly backup?',
    'turn_off_hint' => 'No new copies are made until it is turned on again. Copies already in the bucket stay there.',

    'notice' => [
        'not_set_up' => 'Backups are not set up',
        'not_set_up_hint' => 'Enter the bucket below. The first copy is made straight away, then one every night.',
        'off' => 'Backups are turned off',
        'off_hint' => 'No copy will be made tonight.',
        'late' => 'There is no recent backup',
        'late_hint' => 'The last day has no good copy. The reason is in the list below.',
    ],

    'stats' => [
        'newest' => 'Last good backup',
        'next' => 'Next backup',
        'kept' => 'Copies kept',
        'space' => 'Space used',
        'never' => 'None yet',
        'not_planned' => 'Not planned',
    ],

    'where' => [
        'title' => 'Where backups go',
        'hint' => 'Use a bucket only for backups, with a key that works for that bucket alone.',
        'endpoint' => 'R2 endpoint',
        'bucket' => 'Backup bucket',
        'access_key_id' => 'Access key ID',
        'secret_access_key' => 'Secret access key',
        'keys' => 'Access keys',
        'password' => 'Backup password',
        'password_again' => 'Backup password again',
        'password_hint' => 'At least 12 characters. Keep it safe outside Banij: without it no backup can be opened.',
        'keep_days' => 'Delete copies after (days)',
        'keeps' => 'Copies are deleted after',
        'days' => ':count days',
        'keep_hint' => 'From :min to :max. The newest :always copies always stay.',
        'blank_keeps' => 'Leave blank to keep the saved one.',
        'set' => 'Saved',
        'save' => 'Test and save',
    ],

    'recent' => [
        'title' => 'Recent backups',
        'empty' => 'No backup has been made yet.',
        'when' => 'When',
        'size' => 'Size',
        'by' => 'Started by',
        'status' => 'Status',
        'nightly' => 'Every night',
        'removed' => 'Deleted, kept long enough',
    ],

    'status' => [
        'waiting' => 'Starting',
        'running' => 'Running',
        'done' => 'Done',
        'failed' => 'Failed',
    ],

    'saved' => 'Saved. The first backup starts within a minute.',
    'turned_on' => 'The nightly backup is on.',
    'turned_off' => 'The nightly backup is off.',
    'requested' => 'The backup starts within a minute.',

    'errors' => [
        'required' => 'This is needed before backups can be saved.',
        'same_bucket' => 'This is the bucket your uploaded files are in. Use a different one for backups.',
        'cannot_write' => 'Banij could not put a test file in this bucket and delete it again: :reason',
        'not_set_up' => 'Backups are not set up or are turned off.',
        'interrupted' => 'It was stopped before it finished.',
    ],

    'late' => [
        'subject' => 'Banij\'s database was not backed up',
        'never' => 'No backup of the database has been made yet.',
        'since' => 'The last good backup of the database was made on :when.',
        'what_to_do' => 'Banij tried again every hour last night. The reason is on the Backups page, where you can also start one now.',
        'action' => 'Open Backups',
    ],
];
