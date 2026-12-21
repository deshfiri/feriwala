<?php

/*
 * The Content Library: product content released to Partners (D92).
 */
return [
    // The largest single file, in MB. Files over `parts.from_megabytes` go to
    // Cloudflare R2 in parts; an object copied inside R2 may be at most 5 GB.
    'max_file_megabytes' => min(5120, max(1, (int) env('CONTENT_LIBRARY_MAX_FILE_MB', 1024))),

    'parts' => [
        // From this size a file is sent in parts, each tried again on its own.
        'from_megabytes' => 48,
        'megabytes' => 16,
    ],

    // Uploads no release ever named, and files that were replaced, are deleted
    // after this many hours.
    'abandoned_hours' => max(12, (int) env('CONTENT_LIBRARY_ABANDONED_HOURS', 48)),

    'archives' => [
        // A ZIP is kept this long, and given to everybody who asks for the same files.
        'keep_hours' => max(1, (int) env('CONTENT_LIBRARY_ARCHIVE_HOURS', 24)),

        // Larger than this is refused with a reason: download by type instead.
        'max_megabytes' => max(100, (int) env('CONTENT_LIBRARY_ARCHIVE_MAX_MB', 5120)),

        // One turn on a worker; a larger ZIP goes back in the queue and continues.
        'seconds_per_turn' => 30,

        // Never fill the server: this much stays free while a ZIP is prepared.
        'spare_megabytes' => 1024,
    ],
];
