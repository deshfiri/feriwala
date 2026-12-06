<?php

return [
    'title' => 'System health',
    'intro' => 'Banij checks this itself every minute and tells you in the bell when something is stuck. This page refreshes while it is open.',
    'all_good' => 'Background work is running normally.',
    'refreshed' => 'Checked :when',
    'never' => 'never',
    'stats' => [
        'waiting' => 'Jobs waiting',
        'worker' => 'Queue worker last seen',
        'scheduler' => 'Scheduler last ran',
        'failed' => 'Failed in the last 24 hours',
    ],
    'problems' => [
        'scheduler_quiet' => [
            'title' => 'The scheduler is not running',
            'hint' => 'Retries, store updates and these checks run from the scheduler. Make sure cron runs "php artisan schedule:run" every minute.',
        ],
        'workers_quiet' => [
            'title' => 'No queue worker is running',
            'hint' => 'Jobs are waiting and no worker has picked any up for :minutes minutes. Restart the "banij-queues" workers in Supervisor (or run a deploy).',
            'fallback' => 'Meanwhile the scheduler is draining the queues itself, a minute at a time.',
        ],
        'backlog' => [
            'title' => 'A queue is backing up',
            'hint' => 'More than :count jobs are waiting on a queue. They are being worked; if the number keeps rising, the workers cannot keep up.',
        ],
        'failing' => [
            'title' => 'Jobs are failing',
            'hint' => ':count or more jobs failed in the last hour. The newest are listed below.',
        ],
    ],
    'queues' => [
        'title' => 'Queues',
        'name' => 'Queue',
        'waiting' => 'Waiting',
        'unknown' => 'Could not be read',
        'backlog' => 'Backing up',
        'ok' => 'OK',
    ],
    'failed' => [
        'title' => 'Recently failed jobs',
        'empty' => 'No job has failed.',
        'when' => 'When',
        'job' => 'Job',
        'queue' => 'Queue',
        'error' => 'Error',
    ],
    'fallback_seen' => 'The scheduler last drained the queues itself :when.',
];
