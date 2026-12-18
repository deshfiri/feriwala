<?php

/*
|--------------------------------------------------------------------------
| Background work health
|--------------------------------------------------------------------------
|
| Banij checks its own queues, workers and scheduler every minute, tells the
| Super Admin and System staff when something is stuck, and drains the queues
| itself when no worker is reading them. Admin → System health shows the same
| figures live.
|
*/

return [

    // Every queue a worker must read, most urgent first.
    'queues' => array_values(array_unique(array_filter([
        env('PAYMENT_QUEUE', 'payments'),
        env('SMS_QUEUE', 'sms'),
        env('WEBSITE_WEBHOOK_QUEUE', 'webhooks'),
        env('TRACKING_QUEUE', 'tracking'),
        env('STORE_UPDATE_QUEUE', 'default'),
        'default',
    ]))),

    // A queue with more jobs waiting than this is a backlog worth a look.
    'backlog_alert' => (int) env('HEALTH_BACKLOG_ALERT', 2000),

    // No worker heard from for this long, with jobs waiting, means none is running.
    'worker_quiet_minutes' => (int) env('HEALTH_WORKER_QUIET_MINUTES', 5),

    // The check runs from the scheduler, so a scheduler quiet this long is down.
    'scheduler_quiet_minutes' => (int) env('HEALTH_SCHEDULER_QUIET_MINUTES', 5),

    // This many jobs failing within the last hour is worth a look.
    'failed_alert' => (int) env('HEALTH_FAILED_ALERT', 20),

    // Failed jobs older than this are deleted each night, so System health
    // shows recent trouble only. Long enough to look into one.
    'failed_keep_days' => (int) env('HEALTH_FAILED_KEEP_DAYS', 7),

    // A problem that lasts is said again this often.
    'remind_hours' => (int) env('HEALTH_REMIND_HOURS', 6),

    // When no worker is reading the queues, the scheduler drains them itself
    // for up to this long each minute, until a worker is back.
    'fallback' => [
        'enabled' => (bool) env('HEALTH_FALLBACK_WORKER', true),
        'seconds' => 50,
    ],

];
