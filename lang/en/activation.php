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
        'search_placeholder' => 'Partner ID or its last 6 digits, name, business, email or mobile',
        'caption' => 'Accounts awaiting activation approval',
        'empty_title' => 'Nothing waiting',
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
        'open_help' => 'Hold it to decide yourself. Otherwise it is activated automatically.',
        'held_help' => 'It will not be activated automatically. You can still activate it yourself.',
        'held_by' => 'Held by :name on :at',
        'reason' => 'Reason',
        'hold' => 'Hold for review',
        'release' => 'Release hold',
    ],

    'decision' => [
        'title' => 'Decision',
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

    // Each condition's answer, on its card (D120).
    'state' => [
        'verified' => 'Verified',
        'email_unverified' => 'Email not verified',
        'mobile_unverified' => 'Mobile not verified',
        'approved' => 'Approved',
        'sent_back' => 'Sent back',
        'not_approved' => 'Not approved',
        'paid' => 'Paid',
        'paid_outside' => 'Paid outside',
        'waived' => 'Waived',
        'free' => 'Free package',
        'unpaid' => 'Not paid',
        'submitted' => 'Submitted',
        'not_submitted' => 'Not submitted',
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
        'description' => 'Tick what is wrong. The partner fixes only these.',
        'sections' => [
            'personal' => 'Personal details',
            'business' => 'Business',
            'domain' => 'Preferred domain',
            'kyc' => 'Identity documents',
        ],
        'note' => 'Add a note (optional)',
        'note_for' => 'Your note on :field',
        'reason_for' => 'Reason for :field',
        'own_note' => 'Only my note',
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
            'kyc_section_unknown' => 'That document is not part of this verification.',
            'kyc_document_not_owed' => 'That document was optional, so there is nothing to ask for again.',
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
        'description' => 'The partner sees the new values in their panel.',
        'extension' => 'Ending',
        'reason' => 'Reason for the change',
        'use_owner_mobile' => 'Same as the sign-in mobile (:mobile)',
        'use_owner_email' => 'Same as the sign-in email (:email)',
        'add_address' => 'Add a business address',
        'saved' => 'Saved. The partner\'s details are updated.',
        'errors' => [
            'issuing_country_unknown' => 'Choose a country from the list.',
            'no_documents' => 'No identity documents were sent yet, so there is no country to correct.',
        ],
    ],
];
