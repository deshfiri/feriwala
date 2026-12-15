<?php

/*
 * Files people upload (D71): they are sent by the browser straight to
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
        // refused form is corrected. Shorter than `keep_hours`.
        'claim_hours' => 12,
        // A file no form ever named is deleted after this.
        'keep_hours' => 24,
        // The most files one form sends at once.
        'max_files' => 40,
    ],
];
