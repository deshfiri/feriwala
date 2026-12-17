<?php

/*
 * Files people upload, kept on Cloudflare R2 only (D73).
 */
return [
    'not_ready' => 'Files cannot be uploaded right now: file storage is not connected. Nothing was saved. Please try again later.',
    'not_received' => 'This file did not arrive. Choose it again.',
    'too_large' => 'This file is larger than the :most MB allowed here.',
    'too_many' => 'At most :most file can be sent here.|At most :most files can be sent here.',
    'too_much' => 'These files come to more than :most MB together. Send them in smaller groups.',
    'wrong_type' => 'This kind of file cannot be uploaded here.',

    'check' => [
        'r2_off' => 'Cloudflare R2 is switched off.',
        'not_allowed' => 'The bucket does not let browsers on this site send files to it yet.',
        'rule_added' => 'Banij has just added the rule to the bucket. Cloudflare can take a minute to follow it. Press Check again then.',
        'not_accepted' => 'The bucket did not handle a test file as it should.',
        'unreachable' => 'Cloudflare R2 could not be reached.',
    ],

    'settings' => [
        'title' => 'How files are uploaded',
        'straight' => 'Straight to R2',
        'through_server' => 'Through the server',
        'straight_body' => 'The browser sends each file straight to Cloudflare R2. Banij reads it there once to check it, and keeps no copy here.',
        'through_server_body' => 'Files pass through this server on their way to Cloudflare R2. They are not kept here, but large files are slower to upload.',
        'encrypted_note' => 'Identity documents always come to Banij first, because Banij encrypts them before they are kept on R2.',
        'never_kept' => 'New uploads are never kept on this server. While R2 is switched off, uploads are refused. Originals of files from before R2 was connected are removed once R2 holds the same file.',
        'one_step' => 'One step in Cloudflare',
        'steps' => 'Open Cloudflare, then R2, then the bucket ":bucket", then Settings. Under CORS policy choose Edit, add this rule and save. Then press Check again.',
        'copy_rule' => 'CORS rule',
        'check_again' => 'Check again',
        'checking' => 'Checking…',
        'last_checked' => 'Last checked :at',
        'now_straight' => 'Files now go straight to Cloudflare R2.',
    ],
];
