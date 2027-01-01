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
        'saved' => 'Details saved.',
        'saved_link_sent' => 'Saved. A verification link was sent to the new email.',
        'edit' => 'Edit',
        'not_provided' => 'Not provided',
        'kyc' => [
            'id_document' => 'ID document',
            'given' => 'Already given in their KYC',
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
        'description' => 'A Conditional account needs its wallet to cover the wholesale price and delivery, unless the customer pays online through Banij.',
        'field' => 'Account type',
        'reason' => 'Reason',
        'reason_help' => 'Not shown to the account.',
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
        'ends_now' => 'Now: :end',
        'until' => 'Until :date',
        'until_removed' => 'Until removed',
        'change_action' => 'Change period',
        'change_title' => 'Change how long it is suspended',
        'change_save' => 'Save period',
        'changed' => 'Suspension period changed.',
        'suspend_confirm' => 'Suspend this account now?',
        'suspend_confirm_description' => 'They lose access straight away.',
        'opens_at' => 'It opens again by itself on :date.',
        'errors' => [
            'not_suspended' => 'This account is not suspended.',
        ],
        'mail' => [
            'changed_subject' => 'Your suspension has changed',
            'changed_line' => 'The time your Banij account is suspended for has changed.',
            'changed_open_ended' => 'Your Banij account stays suspended until our team lifts it.',
        ],
        'suspend_action' => 'Suspend',
        'reactivate_title' => 'Lift this suspension',
        'reactivate_action' => 'Reactivate',
        'reason' => 'Reason (staff only)',
        'feedback' => 'Note for the account holder (optional)',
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
        'what_happens' => 'Recorded with your name and reason. No payment is created: it is waived.',
        'reason' => 'Why this account is being completed by hand',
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

    'panel_restricted' => [
        'suspended' => [
            'title' => 'Your account has been suspended',
            'description' => 'You cannot use your account while it is suspended. Contact support and we will help you.',
            'ask_owner' => 'You cannot use this account while it is suspended. Ask the owner of the business to contact support.',
        ],
        'closed' => [
            'title' => 'Account Closed',
            'description' => 'This account is closed and can no longer be used. Your records are kept safely. If you need the account again, contact support.',
            'ask_owner' => 'This account is closed and can no longer be used. Ask the owner of the business to contact support.',
        ],
        'verification' => 'We are still waiting for the verification we asked you for. Send it so we can review your account.',
        'send_verification' => 'Send verification',
        'tickets' => 'My support tickets',
        'menu' => 'Account status',
    ],

    'closure' => [
        'close' => 'Close account',
        'can_close' => 'Everything is settled, so this account can be closed. Nothing in it is deleted, and you can reopen it here at any time.',
        'cannot_close' => 'Settle these first. The account can be closed when nothing is left here.',
        'all_settled' => 'All settled',
        'not_settled' => 'Not settled yet',
        'close_title' => 'Close this account?',
        'close_partner' => 'They are signed out, their websites stop, and they can only contact support.',
        'close_vendor' => 'They are signed out and can only contact support.',
        'closed' => 'Account closed.',
        'reopen' => 'Reopen account',
        'is_closed' => 'Closed',
        'can_reopen' => 'This account is closed. Everything in it is kept, and reopening puts it back as it was.',
        'reopen_title' => 'Reopen this account?',
        'reopen_description' => 'It goes back to how it was before it was closed.',
        'reopened' => 'Account reopened. Its status is :status, as before it was closed.',
        'note' => 'Note for the account holder (optional)',
        // What has to be settled first, one line each.
        'unsettled' => [
            'orders' => 'Orders not finished',
            'cases' => 'Returns and damages not decided',
            'refunds' => 'Refunds not finished',
            'payments' => 'Payments waiting for a decision',
            'profits' => 'Profit not paid to them yet',
            'earnings' => 'Sales whose cash is not confirmed',
            'commissions' => 'Referral rewards not paid yet',
            'owed' => 'Owed to Banij',
            'withdrawals' => 'Withdrawals in progress',
            'held' => 'Money on hold in the wallet',
            'wallet' => 'Money to withdraw from the wallet',
            'purchases' => 'Purchase requests not finished',
            'payables' => 'Banij has not paid them yet',
        ],
        'errors' => [
            'not_settled' => 'Not everything is settled yet: :items.',
            'reason_required' => 'Write a reason first.',
            'already_closed' => 'This account is already closed.',
            'not_closed' => 'Only a closed account can be reopened.',
        ],
        'mail' => [
            'closed_subject' => 'Your account has been closed',
            'closed_line' => 'Your Banij account has been closed and can no longer be used. Your records are kept.',
            'closed_support' => 'If you think this is a mistake, or need the account again, contact support.',
            'reopened_subject' => 'Your account is open again',
            'reopened_line' => 'Your Banij account has been reopened, with all of its records. You can sign in again.',
        ],
    ],
];
