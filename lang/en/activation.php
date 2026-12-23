<?php

return [
    // What the partner submitted (D39).
    'application' => [
        'title' => 'Application',
        'submitted_at' => 'Submitted :at',
        'not_submitted' => 'Not submitted yet.',
        'correction_open' => 'A correction has been requested',
        'verified' => '(verified)',
        'unverified' => '(not verified)',
        'domain' => 'Preferred domain',
        'domain_manual' => 'Check availability and buy by hand. Nothing is bought automatically. Check again before buying.',
        'domain_not_checked' => 'Not checked yet.',
        'domain_check_available' => 'Checked by :by: available.',
        'domain_check_unavailable' => 'Checked by :by: not available — ask the partner for another name.',
        'mark_available' => 'Available',
        'mark_unavailable' => 'Not available',
        'record_check' => 'Record manual check',
        'request_correction' => 'Ask the partner to correct their application',
        'sections_label' => 'What needs correcting',
        'sections' => [
            'personal' => 'Personal details',
            'business' => 'Business details',
            'domain' => 'Preferred domain',
        ],
        'feedback' => 'Message to the partner',
        'reason' => 'Reason (internal)',
        'internal_note' => 'Internal note (optional)',
        'send_correction' => 'Send back for correction',
    ],

    'queue' => [
        'title' => 'Activation approvals',
        'description' => 'Accounts that have met every condition and are waiting on us.',
        'search_placeholder' => 'Partner ID or its last 6 digits, name, business, email or mobile',
        'caption' => 'Accounts awaiting activation approval',
        'empty_title' => 'Nothing waiting',
        'empty_description' => 'No account is currently ready for approval. New ones will appear here.',
        'open' => 'Review',
    ],

    'columns' => [
        'account' => 'Account',
        'country' => 'Country',
        'ready_since' => 'Ready since',
        'waiting' => 'Waiting',
        'status' => 'Status',
    ],

    'waiting' => [
        'today' => 'Today',
        'one_day' => '1 day',
        'days' => ':count days',
    ],

    'detail' => [
        'title' => 'Activation review',
        'account' => 'Account',
        'conditions' => 'Conditions',
        'conditions_help' => 'All three are required before an account can be activated.',
        'history' => 'Account history',
        'no_history' => 'Nothing has changed on this account yet.',
        'back_to_queue' => 'Back to queue',
        'registered_at' => 'Registered',
        'internal_note_label' => 'Internal note',
        'met' => 'Met',
        'subtitle' => ':owner · registered :at',
        'system' => 'System',
        'unmet' => 'Not met',
    ],

    'hold' => [
        'title' => 'Manual review hold',
        'open_help' => 'Accounts that meet every condition are activated automatically. Hold this one to decide it yourself instead.',
        'held_help' => 'This account will not be activated automatically. You can still activate it yourself below.',
        'held_by' => 'Held by :name on :at',
        'reason' => 'Reason',
        'hold' => 'Hold for review',
        'release' => 'Release hold',
    ],

    'decision' => [
        'title' => 'Decision',
        'description' => 'Recorded against your name. Activation is the point an account can begin trading.',
        'approve' => 'Approve and activate',
        'corrections' => 'Send back for corrections',
        'suspend' => 'Suspend this application',
        'not_ready' => 'This account does not meet every condition yet.',
        'not_permitted' => 'Your role does not include approving activations.',
        'approve_confirm' => 'Activate this account?',
        'suspend_title' => 'Suspend this application?',
        'suspend_help' => 'The partner cannot carry on setting up until Banij reactivates the account.',
        'note' => 'Note to the account holder (optional)',
        'reason' => 'Reason',
        'reason_help' => 'Kept internally, on the record of this decision.',
        'feedback' => 'What the applicant sees',
        'internal_note' => 'Internal note (optional)',
        'submit' => 'Record decision',
        'suspend_warning' => 'Suspending is not something the applicant can undo.',
    ],

    // The four conditions, as figures (D117).
    'conditions' => [
        'verified' => 'Email and mobile',
        'kyc' => 'Identity documents',
        'payment' => 'Activation payment',
        'application' => 'Application',
    ],

    // What the partner gave, as staff read it (D117).
    'details' => [
        'issuing_country' => 'Document issued by',
        'legal_name' => 'Legal name',
        'login_mobile' => 'Sign-in mobile',
        'login_email' => 'Sign-in email',
        'business_name' => 'Business name',
        'business_mobile' => 'Business mobile',
        'business_email' => 'Business email',
        'business_address' => 'Business address',
        'domain' => 'Domain',
        'domain_check' => 'Availability',
        'domain_available' => 'Available',
        'domain_unavailable' => 'Not available',
        'verified' => 'Verified',
        'unverified' => 'Not verified',
    ],

    // Sending an application back, field by field (D117).
    'send_back' => [
        'open' => 'Send back for correction',
        'title' => 'Send back for correction',
        'description' => 'Tick exactly what is wrong. The partner is asked to fix only these, with your note beside each.',
        'sections' => [
            'personal' => 'Personal details',
            'business' => 'Business',
            'domain' => 'Preferred domain',
            'kyc' => 'Identity documents',
        ],
        'kyc_help' => 'Reopens just this part of their verification. Everything else stays approved.',
        'note' => 'What is wrong (optional)',
        'note_for' => 'What is wrong with :field',
        'message' => 'Message to the partner',
        'reason' => 'Reason (internal)',
        'internal_note' => 'Internal note (optional)',
        'picked' => ':count chosen',
        'submit' => 'Send back',
        'sent' => 'Sent back. The partner has been told exactly what to fix.',
        'sent_back' => 'Sent back',
        'open_title' => 'Sent back for correction. Waiting for the partner.',
        'errors' => [
            'nothing_chosen' => 'Tick at least one thing to send back.',
            'kyc_not_approved' => 'The identity documents are not approved, so there is nothing approved to send back. Use the KYC review instead.',
            'kyc_no_sections' => 'These documents were sent before verification had parts, so they cannot be sent back one part at a time. Use the KYC review instead.',
            'kyc_section_unknown' => 'That part of the verification does not exist.',
        ],
    ],

    // Banij correcting the application for the partner (D117).
    'edit' => [
        'button' => 'Edit',
        'title' => [
            'personal' => 'Edit personal details',
            'business' => 'Edit business',
            'domain' => 'Edit preferred domain',
        ],
        'description' => 'This changes the partner\'s own details, not a copy. They see the new values in their panel.',
        'extension' => 'Ending',
        'reason' => 'Reason for the change',
        'saved' => 'Saved. The partner\'s details are updated.',
    ],
];
