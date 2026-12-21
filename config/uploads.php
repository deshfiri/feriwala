<?php

/*
 * Files people upload (D73): they are sent by the browser straight to
 * Cloudflare R2 and kept nowhere else.
 */
return [
    /*
     * On the live site a file is only ever kept on R2. While R2 is switched off
     * an upload is refused, rather than left on the server's own disk. Off on a
     * developer's machine and in tests, which have no R2.
     */
    'r2_only' => (bool) env('UPLOADS_R2_ONLY', env('APP_ENV') === 'production'),

    'direct' => [
        // Where files wait in the bucket until the form they belong to is sent.
        'folder' => 'incoming',

        // How long the signed address to send one file to stays good.
        'address_minutes' => 30,

        // How long a form may still name a file it has sent, such as after a
        // refused form is corrected, and how many times.
        'claim_hours' => 6,
        'claims' => 5,

        // The most one form's files come to together, or its one file when the
        // form takes a larger one: they are read back and checked while the form
        // is answered.
        'most_megabytes_together' => 300,

        // A file no form ever named is deleted after this: later than it could
        // still be named.
        'keep_hours' => 7,

        /*
         * What may wait in the bucket, whose public address serves anything
         * whose name is known: the pictures, videos and documents the forms
         * take. Never a page or a script, which could be shown to somebody as
         * Banij's own. A file of another kind is not sent.
         */
        'types' => [
            'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif',
            'image/x-icon', 'image/vnd.microsoft.icon',
            'video/mp4', 'video/webm', 'video/quicktime', 'video/ogg',
            'application/pdf',
        ],

        // And on the admin panel's forms, which take these for a product.
        'staff_types' => [
            // The Content Library takes whatever a camera or a phone makes (D92).
            'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'image/bmp', 'image/x-ms-bmp', 'image/tiff',
            'video/x-m4v', 'video/x-matroska', 'video/matroska', 'video/x-msvideo', 'video/vnd.avi', 'video/x-ms-asf', 'video/x-ms-wmv', 'video/3gpp', 'video/3gpp2', 'video/mpeg',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
    ],
];
