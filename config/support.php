<?php

/*
 * Partner support tickets. Every value here is an operational default from the
 * specification, not a confirmed Banij policy: confirm before relying on it.
 */
return [
    // A resolved or closed ticket may be reopened by the partner within this many days.
    'reopen_window_days' => (int) env('SUPPORT_REOPEN_WINDOW_DAYS', 7),

    'attachments' => [
        'max_files' => (int) env('SUPPORT_ATTACHMENTS_MAX_FILES', 5),
        // Bytes. Images and PDFs up to 10 MB, videos up to 25 MB.
        'max_bytes' => (int) env('SUPPORT_ATTACHMENT_MAX_BYTES', 10 * 1024 * 1024),
        'max_video_bytes' => (int) env('SUPPORT_ATTACHMENT_MAX_VIDEO_BYTES', 25 * 1024 * 1024),
        // MIME type (read from the file's own bytes) => stored extension.
        'mime_types' => [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
        ],
    ],

    // Messages a partner may send per minute, across their tickets.
    'partner_messages_per_minute' => 10,
];
