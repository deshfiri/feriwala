<?php

// What a staff member is told when a Super Admin changes their login (D107).
return [
    'fields' => [
        'name' => 'name',
        'email' => 'email',
        'mobile' => 'mobile number',
        'password' => 'password',
    ],
    'mail' => [
        'subject' => 'Your Banij staff login was changed',
        'changed' => 'A Super Admin changed your :what.',
        'signed_out' => 'You have been signed out everywhere. Sign in again with the new password.',
        'not_you' => 'If you did not expect this, contact your Super Admin.',
    ],
];
