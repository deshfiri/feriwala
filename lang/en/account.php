<?php

return [
    'profile_edit' => [
        'title' => 'Edit details',
        'description' => 'Every field shows what is on record now. Change what is wrong and save once.',
        'vendor_description' => 'Every field shows what is on record now. Change what is wrong and save once. Identity documents are checked on the KYC tab.',
        'steps' => [
            'personal' => 'Personal information',
            'contact' => 'Contact information',
            'business' => 'Business information',
            'registration' => 'Business registration & documents',
            'addresses' => 'Business & warehouse address',
        ],
        'fields' => [
            'legal_name' => 'Legal name',
            'date_of_birth' => 'Date of birth',
            'gender' => 'Gender',
            'country' => 'Country of residence',
            'mobile' => 'Sign-in mobile',
            'email' => 'Sign-in email',
            'issuing_country' => 'Document issued by',
            'business_name' => 'Business name',
            'business_mobile' => 'Business mobile',
            'business_email' => 'Business email',
            'detailed_address' => 'Detailed address',
            'domain' => 'Preferred domain',
        ],
        'discard_title' => 'Discard your changes?',
        'discard_description' => 'What you changed here has not been saved.',
        'discard' => 'Discard',
        'email_locked' => 'The sign-in email cannot be changed.',
        'saved' => 'Details saved.',
        'edit' => 'Edit',
        'not_provided' => 'Not provided',
        'kyc' => [
            'id_document' => 'ID document',
            'locked' => 'Locked: their KYC is under review',
            'not_asked' => 'Not asked in their KYC',
        ],
        'package' => [
            'name' => 'Package',
            'status' => 'Status',
            'paid' => 'Amount paid',
            'given' => 'How it was given',
            'expires' => 'Ends on',
        ],
        'more' => '+:count more',
        'facts' => [
            'id_number' => 'National ID number',
            'website' => 'Website',
            'trade_licence' => 'Trade licence number',
            'tin' => 'TIN number',
            'bin' => 'BIN number',
            'address' => 'Address',
            'date_of_birth' => 'Date of birth',
        ],
        'cards' => [
            'personal' => 'Personal details',
            'business' => 'Business details',
        ],
        'parts' => [
            'personal' => [
                'title' => 'Edit personal details',
                'description' => 'The owner\'s own details and how they sign in. Each field shows what is on record now.',
                'vendor_description' => 'The contact person\'s details. Each field shows what is on record now.',
            ],
            'business' => [
                'title' => 'Edit business details',
                'description' => 'The business\'s own name, contacts and address. Each field shows what is on record now.',
                'vendor_description' => 'The business, its registration numbers and its addresses. Each field shows what is on record now.',
            ],
            'domain' => [
                'title' => 'Edit preferred domain',
                'description' => 'The website address asked for while the account is being set up.',
            ],
        ],
        'submitted' => [
            'title' => 'Submitted for verification',
            'empty' => 'Nothing has been sent for verification yet.',
        ],
    ],

    'edit_details' => [
        'action' => 'Edit details',
        'title' => 'Edit partner details',
        'description' => 'Correct the business name and the owner\'s details. Email and mobile are what the owner signs in with. Their verification status is kept as it is.',
        'fields' => [
            'business_name' => 'Business name',
            'name' => 'Owner name',
            'email' => 'Email',
            'mobile' => 'Mobile',
            'date_of_birth' => 'Date of birth',
            'gender' => 'Gender',
            'country' => 'Country',
            'nationality' => 'Nationality',
        ],
        'not_set' => 'Not set',
        'reason' => 'Reason',
        'reason_help' => 'Recorded in the audit trail with the old and new values. Not shown to the partner.',
        'submit' => 'Save changes',
    ],

    'account_type' => [
        'change' => 'Change',
        'action' => 'Change account type',
        'title' => 'Change account type',
        'description' => 'Both types work the same way. A Conditional account can take a website or manual order only when its wallet covers the wholesale price and delivery charge, unless the customer pays online through Banij.',
        'field' => 'Account type',
        'reason' => 'Reason',
        'reason_help' => 'Recorded in the audit trail. Not shown to the account.',
        'submit' => 'Save',
        'changed' => 'Account type updated.',
    ],

    // The figures at the top of a partner's or vendor's admin page.
    'summary' => [
        'status' => 'Account status',
        'kyc' => 'KYC',
        'package' => 'Package',
        'no_package' => 'No package',
        'until' => 'Until :date',
        'products' => 'Products supplied',
        'since' => 'Member since',
        'activated_on' => 'Activated :date',
        'verified_on' => 'Verified :date',
    ],

    'status_card' => [
        'title' => 'Account status',
        'help' => 'Suspend the account, or bring a suspended one back. The reason is kept in its history.',
    ],

    'detail' => [
        'open_review' => 'Open activation review',
        'back' => 'Back to partners',
        'title' => 'Business account',
        'back_to_queue' => 'Back to queue',

        'identity' => 'Identity and contact',
        'partner_number' => 'Partner ID',
        'owner' => 'Owner',
        'email' => 'Email',
        'mobile' => 'Mobile',
        'country' => 'Country',
        'registered_at' => 'Registered',
        'activated_at' => 'Activated',
        'identity_status' => 'Sign-in status',

        'verification' => 'Verification history',
        'verification_help' => 'Every verification this account has been through, newest first. Ones an administrator asked for show the reason and the instructions that were sent.',
        'no_verification' => 'This account has never submitted verification.',
        'entry' => 'Verification',
        'documents_count' => ':count uploaded',
        'asked_for' => 'Asked for',
        'submitted' => 'Submitted :date',
        'reviewed' => 'Reviewed :date',
        'due' => 'Due :date',
        'requested_by' => 'Requested by :name on :date',
        'internal_reason' => 'Internal reason',
        'instructions_sent' => 'Instructions sent',
        'withdrawn_by' => 'Withdrawn by :name on :date',
        'consequence_pending' => ':label (after the deadline)',
        'required' => 'Required',
        'optional' => 'Optional',

        'subscription' => 'Package',
        'onboarding' => 'Setup progress',
        'no_subscription' => 'This account is not on a package.',
        'payments' => 'Payments',
        'no_payments' => 'No payments yet.',
        'staff' => 'Staff',
        'no_staff' => 'No staff beyond the owner.',
        'status_history' => 'Status history',
        'no_status_history' => 'No status changes recorded.',
        'by_system' => 'System',
    ],

    'suspension' => [
        'suspend_title' => 'Suspend this account',
        'suspend_description' => 'The business stops trading immediately, and its invited staff lose the ERP with it. Suspension is reversible.',
        'suspend_action' => 'Suspend',
        'reactivate_title' => 'Lift this suspension',
        'reactivate_description' => 'The business can trade again from the moment you confirm.',
        'reactivate_action' => 'Reactivate',
        'reason' => 'Internal reason',
        'reason_help' => 'Recorded against your name. Never shown to the account holder.',
        'feedback' => 'Note for the account holder (optional)',
        'feedback_help' => 'The only thing they are sent. Leave blank to tell them nothing beyond the change itself.',
    ],

    'kyc_update' => [
        'action' => 'Request verification update',
        'title' => 'Request a verification update',
        'description' => 'Opens a new verification and notifies the account owner. The account keeps trading while it is open.',

        'reason' => 'Internal reason',
        'reason_help' => 'Why we are asking. Recorded in the audit trail and never shown to the account holder.',
        'instructions' => 'Instructions for the account holder',
        'instructions_prefill' => 'Please verify again: :items. Send it from your verification page.',
        'instructions_help' => 'What they need to do. Sent with the notification — "update your verification" on its own produces the same documents back.',

        'deadline' => 'Deadline',
        'deadline_help' => 'Leave empty to use the configured window.',

        'verifications' => 'What to ask for again',
        'verifications_help' => 'Identity covers whichever document they choose, with the selfie if the requirement set asks for one. Leave everything ticked to ask for the whole requirement set.',
        'verifications_none' => 'There is no default requirement set for partners yet. Set one in Settings → Verification requirements first.',
        'item_choice' => ':options',
        'item_choice_selfie' => ':options, and a selfie',
        'item_or' => ':list or :last',
        'item_and' => ':list and :last',
        'items_empty' => 'Choose at least one thing to ask for.',
        'items_unknown' => 'That is not something this requirement set asks for. Reload the page and try again.',
        'documents' => 'Documents to ask for',
        'documents_help' => 'Leave all selected to ask for everything this account is subject to.',
        'documents_none' => 'No document types apply to this account yet.',
        'select_all' => 'Select all',
        'clear_all' => 'Clear all',

        'consequences' => 'While this is outstanding',
        'consequences_help' => 'Optional. Notify only is the default — the business keeps trading while it answers.',
        'after_deadline_only' => 'Applies only after the deadline passes.',

        'confirm' => 'The owner will be notified as soon as you send this.',
        'submit' => 'Send request',
        'cancel' => 'Cancel',
        'sending' => 'Sending…',
        'unavailable' => 'Cannot request an update',
    ],

    /*
     * Withdrawing a request nobody answered (§7.2). The round is kept — it is
     * evidence that we asked — so nothing here says "delete".
     */
    'kyc_withdraw' => [
        'action' => 'Withdraw request',
        'title' => 'Withdraw this verification request',
        'description' => 'The request stays in the account history, marked withdrawn.',
        'reason' => 'Why it is being withdrawn',
        'reason_help' => 'Kept in the account history beside the request it cancels.',
        'confirm' => 'Any restrictions this request imposed are lifted immediately, and the owner is notified.',
        'submit' => 'Withdraw request',
        'cancel' => 'Cancel',
        'withdrawing' => 'Withdrawing…',
    ],

    /*
     * Finishing onboarding by hand: contacts confirmed, KYC approved, the
     * activation payment waived, account activated.
     */
    'complete_manually' => [
        'action' => 'Complete & activate',
        'title' => 'Complete this account and activate it',
        'description' => 'Confirms the owner’s email and mobile, approves KYC, waives the activation payment and activates the account in one step.',
        'what_happens' => 'Each of these is recorded against your name with the reason below. No payment is created: the waiver is recorded on the account instead.',
        'reason' => 'Why this account is being completed by hand',
        'reason_help' => 'Kept in the account history and the audit log. Required.',
        'submit' => 'Complete & activate',
        'cancel' => 'Cancel',
        'working' => 'Completing…',
        'done' => 'Account completed and activated.',
    ],

    /*
     * Opening a partner's or a Vendor's own dashboard as its holder.
     */
    'dashboard_access' => [
        'open' => 'Open dashboard',
        'open_hint' => 'Opens in a new tab as this account holder.',
        'banner' => 'You are viewing :name’s dashboard as an administrator.',
        'return' => 'Return to admin',
    ],
];
