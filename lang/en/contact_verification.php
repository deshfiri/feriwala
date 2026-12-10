<?php

return [
    'channels' => [
        'email' => 'Email address',
        'mobile' => 'Mobile number',
    ],

    'methods' => [
        'mobile_otp' => 'Mobile code',
        'email_otp' => 'Email code',
        'email_link' => 'Email link',
        'manual' => 'Verified by staff',
    ],

    'check_methods' => [
        'phone_call' => 'Phone call',
        'video_call' => 'Video call',
        'in_person' => 'In person',
        'document_check' => 'Document check',
        'other' => 'Other',
    ],

    'events' => [
        'code_sent' => 'Code sent',
        'verified' => 'Verified',
        'manually_verified' => 'Verified by staff',
        'reset' => 'Verification reset',
        'contact_changed' => 'Contact changed',
        'failed' => 'Wrong code entered',
    ],

    'errors' => [
        'no_contact' => 'There is nothing on file to send a code to.',
        'already_verified' => 'This is already verified.',
        'already_verified_kept' => 'This is already verified; the original verification is kept.',
        'not_verified' => 'This is not verified, so there is nothing to reset.',
        'reason_required' => 'A reason is required.',
        'wrong_code' => 'That code is not right, or it has expired. Check it, or send a new one.',
        'too_soon' => 'Please wait :seconds seconds before sending another code.',
        'sms_off' => 'Verification texts are switched off at the moment.',
    ],

    'mail' => [
        'code_subject' => 'Your verification code',
        'code_intro' => 'Use this code to verify your email address:',
        'code_expiry' => 'It works once and expires in :minutes minutes.',
        'link_subject' => 'Verify your mobile number',
        'link_intro' => 'We sent a verification code to your mobile number. Open the page below and type it in.',
        'open_page' => 'Open the verification page',
        'never_share' => 'Never share this code with anyone, including Banij staff. We will never ask you for it.',
    ],

    'page' => [
        'title' => 'Verify your contact details',
        'email_title' => 'Verify your email address',
        'mobile_title' => 'Verify your mobile number',
        'sent_to' => 'We sent a code to :contact.',
        'code' => 'Verification code',
        'verify' => 'Verify',
        'resend' => 'Send a new code',
        'resend_in' => 'Send a new code in :seconds s',
        'sent' => 'A new code is on its way.',
        'done_title' => 'Verified',
        'done' => 'Thank you. Your :channel is verified. You can close this page.',
        'expired_title' => 'This link has expired',
        'expired' => 'Ask the Banij team for a new verification link, or verify after signing in.',
        'never_share' => 'Never share your code with anyone, including Banij staff.',
    ],

    'admin' => [
        'send_code' => 'Send code',
        'resend_code' => 'Resend code',
        'code_sent' => 'Code sent. The person types it themselves; staff never see it.',
        'copy_link' => 'Copy verification page link',
        'link_copied' => 'Link copied',
        'reset' => 'Reset verification',
        'reset_title' => 'Reset :channel verification',
        'reset_help' => 'The person will need to verify it again. The account status does not change.',
        'reset_done' => 'Verification reset.',
        'manual_title' => 'Verify :channel by hand',
        'manual_help' => 'Only after you have checked, another way, that this contact is theirs. Recorded as a staff verification, never as a code.',
        'check_method' => 'How you checked',
        'remarks' => 'Remarks',
        'evidence' => 'Supporting evidence (optional)',
        'confirm' => 'I confirm I checked this contact belongs to this person.',
        'history' => 'Verification history',
        'history_empty' => 'No verification activity yet.',
        'method' => 'Method',
        'by' => 'By',
    ],
];
