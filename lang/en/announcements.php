<?php

/*
 * Admin → Partner updates: what Banij sends its partners by email, SMS and the
 * notification bell.
 */
return [
    'title' => 'Partner updates',
    'description' => 'Send your partners news, changes and reminders by email, SMS or the notification bell.',
    'not_delivering' => 'Emailed updates are not being delivered: the Banij email server is not set up, so email is only written to the server log. Set it up in Settings → Messaging first.',
    'compose' => 'New update',
    'compose_help' => 'Choose who it goes to and how. Email and SMS have their own wording, because an SMS has to be short.',
    'audience' => 'Send to',
    'audiences' => [
        'all' => 'All partners',
        'activated' => 'Activated partners',
        'onboarding' => 'Partners still signing up',
        'selected' => 'Selected partners',
    ],
    'audience_count' => '{0} No partners|{1} 1 partner|[2,*] :count partners',
    'channels' => 'Send by',
    'channel' => [
        'email' => 'Email',
        'sms' => 'SMS',
        'bell' => 'Notification bell',
    ],
    'channel_help' => [
        'email' => 'Sent in Banij\'s email design, with your text in the middle.',
        'sms' => 'Only to partners with a verified Bangladeshi mobile number. Partners abroad are skipped.',
        'bell' => 'Shows in their dashboard bell with the email subject.',
    ],
    'search_partners' => 'Search partners by business, name, email or mobile',
    'selected_count' => '{0} No partners selected|{1} 1 partner selected|[2,*] :count partners selected',
    'remove' => 'Remove',
    'email_section' => 'Email',
    'email_subject' => 'Subject',
    'email_body' => 'Message',
    'email_body_help' => 'Format with the toolbar: headings, bold, lists, quotes and links. It arrives in Banij\'s email design, signed "Best regards, Banij".',
    'sms_section' => 'SMS',
    'sms_body' => 'SMS text',
    'sms_counter' => ':count / :max characters · :parts SMS',
    'send' => 'Send update',
    'confirm_title' => 'Send this update?',
    'confirm_body' => 'It goes to :audience by :channels. This cannot be undone.',
    'sent' => '{0} Update saved, but no partner matched.|{1} Update is being sent to 1 partner.|[2,*] Update is being sent to :count partners.',
    'history' => 'Sent updates',
    'history_empty' => 'No updates sent yet.',
    'recipients' => '{1} 1 partner|[2,*] :count partners',
    'sent_by' => 'Sent by :name',
    'results' => [
        'sent' => ':count sent',
        'skipped' => ':count skipped',
        'failed' => ':count failed',
        'pending' => ':count sending',
    ],
    'mail' => [
        'greeting' => 'Hello :name,',
        'regards' => 'Best regards,',
    ],
];
