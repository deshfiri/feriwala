<?php

return [
    'stepper' => [
        'aria_label' => 'Activation progress',
        'done' => 'Completed',
        'current' => 'In progress',
        'blocked' => 'Needs your attention',
        'upcoming' => 'Not started',
        'position' => 'Step :current of :total',
    ],

    // The onboarding order (D39).
    'steps' => [
        'registration' => 'Register',
        'verification' => 'Verify',
        'package' => 'Package',
        'payment' => 'Payment',
        'kyc' => 'Identity',
        'business' => 'Business',
        'review' => 'Submit',
        'approval' => 'Verification',
    ],

    // The one thing to do next.
    'actions' => [
        'verify_mobile' => 'Verify your mobile number',
        'verify_email' => 'Verify your email address',
        'choose_package' => 'Choose your package',
        'pay' => 'Complete your payment',
        'submit_kyc' => 'Verify your identity',
        'update_kyc' => 'Update your identity documents',
        'business' => 'Set up your business',
        'review' => 'Review and submit your application',
        'correct' => 'Correct your application',
    ],

    'blocked' => [
        'kyc_rejected' => 'Your identity documents could not be verified.',
        'kyc_correction' => 'Your identity documents need a correction.',
        'correction' => 'Our team has asked you to correct your application.',
        'suspended' => 'This account is suspended. Contact support.',
        'closed' => 'This account is closed.',
    ],

    // A step that is not open yet, or no longer (D109).
    'locked' => [
        'package' => 'Your package is already settled. Continue with the next step.',
        'payment' => 'There is nothing to pay at this step. Continue with the next step.',
        'kyc' => 'Complete your package payment before verifying your identity.',
    ],

    // Banij chose the package, or waived its payment (D109).
    'assigned' => [
        'heading' => 'Banij has assigned you the :package package',
        'heading_unnamed' => 'Banij has assigned your package',
        'due' => 'You do not need to choose a package. Complete the payment for it to continue.',
        'paid' => 'Your payment for it has been received.',
        'waived' => 'Banij has waived the payment for it, so there is nothing to pay. Continue with the next step.',
        'awaiting_banij' => 'Our team will confirm how it is paid for. We will let you know.',
        'continue' => 'Continue setting up',
    ],

    /*
     * Proving a mobile or email during onboarding (D113): the owner's new
     * mobile on personal details, and a business mobile or email of its own.
     */
    'contact' => [
        'change_mobile' => 'Change your mobile number',
        'change_mobile_hint' => 'We send a code to the new number. Your current number stays until you enter it.',
        'new_mobile' => 'New mobile number',
        'verify' => 'Verify',
        'new_number' => 'This is a new number',
        'new_address' => 'This is a new email',
        'send_again' => 'Send again',
        'send_again_in' => 'Send again in :seconds s',
        'code' => 'Code',
        'code_sent' => 'Enter the 6-digit code we sent to :mobile.',
        'failed' => 'That did not go through. Wait a minute, then try again.',
        'link_sent' => 'We sent a link to :email. Open it to verify this address.',
        'link_waiting' => 'Waiting for you to open the link…',
        'mobile_changed' => 'Your mobile number is changed and verified.',
        'mobile_proved' => 'Mobile number verified.',
        'email_proved' => 'Your business email is verified.',
        'email_proved_sign_in' => 'Your business email is verified. Sign in to carry on setting up.',
        'sms_off' => 'Codes by SMS are switched off at the moment. Use your personal number, or try again later.',
        'mail' => [
            'subject' => 'Verify your business email for Banij',
            'intro' => 'Open the link below to confirm this email address for :business.',
            'action' => 'Verify email',
            'expires' => 'The link works for :minutes minutes.',
            'not_you' => 'If you did not ask for this, you can ignore this email.',
        ],
    ],

    'refused' => [
        'code_wrong' => 'That code is wrong or has expired. Send a new one.',
        'business_mobile_unproved' => 'Verify this mobile number with the code we send before you save.',
        'business_email_unproved' => 'Verify this email with the link we send before you save.',
        'not_onboarding' => 'This account is not in onboarding.',
        'pay_first' => 'Complete your package payment first.',
        'already_submitted' => 'Your application has been submitted and is being verified.',
        'kyc_first' => 'Submit your identity documents first.',
        'business_first' => 'Complete your business setup first.',
        'address_required' => 'Enter your residential address.',
        'mobile_invalid' => 'Enter a valid mobile number for the selected country.',
        'mobile_unreadable' => 'Your mobile number needs updating before we can save your address. Re-enter it above.',
        'mobile_locked' => 'Your mobile number is verified, so it cannot be changed here. You can change it in Settings once your account is set up. If it is wrong, contact support.',
        'mobile_taken' => 'This mobile number is already used by another account.',
        'extension_not_offered' => 'Choose one of the extensions offered.',
        'domain_name_invalid' => 'Use only lowercase letters, numbers and hyphens, not starting or ending with a hyphen.',
    ],

    'mobile' => [
        'country' => 'Country code',
        'number' => 'Mobile number',
        'help' => 'Choose the country, then enter the number without the country code.',
        'invalid' => 'Enter a valid :country mobile number, like :example.',
        'search_country' => 'Search country or code',
        'no_country' => 'No country found.',
    ],

    'details' => [
        'detailed_address' => 'House and road',
    ],

    'business' => [
        'title' => 'Business setup',
        'heading' => 'Set up your business',
        'description' => 'Only what we need to establish your online store.',
        'name' => 'Business or shop name',
        'domain_check_disclaimer' => 'Checked with the domain registry just now. It is not reserved for you until your application is approved and our team buys it.',
        'mobile' => 'Business mobile number',
        'email' => 'Business email address',
        'address' => 'Business address',
        'optional' => 'Optional',
        'save' => 'Save and continue',
        'back' => 'Back to identity verification',
        'contact_hint' => 'If you change the number or email here, verify the new one before you continue.',
        'shop' => 'Your business',
    ],

    'review' => [
        'title' => 'Review your application',
        'heading' => 'Review and submit',
        'description' => 'Check your information. After you submit, our team verifies it before your account is activated.',
        'personal' => 'Personal details',
        'business' => 'Business',
        'domain' => 'Preferred domain',
        'kyc' => 'Identity verification',
        'edit' => 'Edit',
        'kyc_submitted' => 'Documents submitted',
        'kyc_approved' => 'Approved',
        'kyc_missing' => 'Not submitted yet',
        'kyc_note_approved' => 'Your identity documents are checked and approved.',
        'kyc_note_missing' => 'Send your identity documents before you submit.',
        'personal_mobile' => '(personal)',
        'personal_email' => '(personal)',
        'no_address' => 'Not given',
        'confirm' => 'I confirm this information is correct and complete.',
        'submit' => 'Submit application',
        'correction' => 'Our team asked you to correct this:',
        'name' => 'Name',
        'email' => 'Email',
        'mobile' => 'Mobile',
        'country' => 'Country of residence',
        'nationality' => 'Nationality',
        'date_of_birth' => 'Date of birth',
        'address' => 'Address',
    ],

    'pending' => [
        'heading' => 'Application submitted successfully',
        'body' => 'Your application is pending verification. Our team will review your information within an estimated 24–48 hours and a Banij representative will contact you.',
        'invoice' => 'View your invoice',
        'kyc_in_review' => 'Your identity documents are being reviewed.',
    ],

    'status' => [
        'title' => 'Activation status',
        'complete_heading' => 'Your account is active',
        'incomplete_heading' => 'Setting up your account',
        'complete_description' => 'Everything is ready. You can start using Banij.',
        'incomplete_description' => 'A few steps remain before you can start trading.',
        'next_step' => 'Your next step',
        'continue' => 'Continue',
        'complete' => 'Complete',
        'already_active' => 'Your account is active. Everything is ready to use.',
        'waiting' => 'Waiting for our review',
        'help' => 'Need help?',
        'contact_support' => 'Contact support',
    ],

    'checkout' => [
        'title' => 'Checkout',
        'heading' => 'Complete your activation',
        'description' => 'Check your order, choose how to pay, and you are taken to pay securely.',
        'order' => 'Your order',
        'validity' => 'Valid for :days days',
        'change_package' => 'Change package',
        'pay_title' => 'Payment method',
        'total_payable' => 'Total payable',
        'pay_with' => 'How would you like to pay?',
        'no_gateway' => 'No payment method is available right now. Please contact support.',
        'pay' => 'Pay :amount',
        'processing' => 'Taking you to pay…',
        'redirect_notice' => 'You will be taken to your bank or wallet to complete this securely.',
        'address' => [
            'heading' => 'Billing address',
            'description' => 'Online payments are made with your billing address. Add it once: it is kept for every payment after, and you can change it under Settings → Billing address.',
            'line_1' => 'House, road and street',
            'area' => 'Area (optional)',
            'city' => 'City or thana',
            'district' => 'District',
            'postcode' => 'Postcode',
        ],
    ],

    // What Banij asked the partner to fix, field by field (D117).
    'correction' => [
        'fix_these' => 'Please fix these:',
        'fix_this' => 'Banij asked you to fix this.',
        'fix_this_note' => 'Banij asked you to fix this: :note',
        'fields' => [
            'legal_name' => 'Legal name',
            'nationality' => 'Nationality',
            'country' => 'Country of residence',
            'business_name' => 'Business name',
            'business_mobile' => 'Business mobile',
            'business_email' => 'Business email',
            'business_address' => 'Business address',
            'domain' => 'Preferred domain',
        ],
    ],
];
