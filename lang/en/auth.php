<?php

/*
 * Authentication messages and the sign-in, registration and recovery screens (§6).
 *
 * The first three lines are the ones Laravel's own guard and throttle read.
 * `failed` says the credentials do not match, and deliberately not which half of
 * them: naming the email would turn the form into a way of asking whether an
 * address has an account here.
 */

return [
    'failed' => 'These credentials do not match our records.',

    'password' => 'The provided password is incorrect.',

    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',

    // For a page left open since before signing in.
    'already_signed_in' => 'You are already signed in. Refresh the page to continue.',

    'login' => [
        // One screen for all three panels; the heading is what tells them apart.
        'heading' => [
            'partner' => 'Partner login',
            'admin' => 'Admin login',
            'supplier' => 'Vendor login',
        ],
        'intro' => 'Sign in to access your workspace and continue managing your business.',
        'passkey' => 'Sign in with a passkey',
        'passkey_loading' => 'Signing in...',
        'separator' => 'or',
        'email' => 'Email address',
        'email_placeholder' => 'email@example.com',
        'password' => 'Password',
        'password_placeholder' => 'Enter your password',
        'forgot' => 'Forgot password?',
        'remember' => 'Remember me',
        'submit' => 'Sign in',
        'submitting' => 'Signing in...',
        'new_here' => 'New to Banij?',
        'create_account' => 'Register an account',
        // Where the Partner's sign-up link is: these accounts are opened for people.
        'admin_access' => 'New to the team? Ask an administrator.',
        'supplier_access' => 'New vendor? Banij registers your account.',
    ],

    'showcase' => [
        'eyebrow' => 'One connected workspace',
        'heading' => 'Run your business',
        'heading_muted' => 'with more control.',
        'description' => 'Track orders, monitor performance and manage day-to-day operations from one connected workspace.',
        'overview' => 'Overview',
        'dashboard' => 'Business Dashboard',
        'this_month' => 'This month',
        'orders' => 'Orders',
        'orders_change' => '+12.5% this month',
        'revenue' => 'Revenue',
        'total_revenue' => 'Total revenue',
        'customers' => 'Customers',
        'active_customers' => 'Active customers',
        'sales_overview' => 'Sales Overview',
        'performance' => 'Performance over time',
        'trust' => 'Built to keep your business moving.',
    ],

    'register' => [
        'title' => 'Register',
        'layout_title' => 'Register an account',
        'layout_description' => 'Enter your details to register your account.',
        'name' => 'Full legal name',
        'name_placeholder' => 'Name as shown on ID',
        'email' => 'Email address',
        'mobile' => 'Mobile number',
        'password' => 'Password',
        'password_placeholder' => 'Password',
        'password_confirmation' => 'Confirm password',
        'password_confirmation_placeholder' => 'Confirm password',
        'optional_legend' => 'Optional — you can add these later',
        'date_of_birth' => 'Date of birth',
        'gender' => 'Gender',
        'gender_unspecified' => 'Not specified',
        'country' => 'Country of residence',
        'nationality' => 'Nationality',
        'nationality_placeholder' => 'Bangladeshi',
        'agree' => 'By registering an account, you accept the :terms and the :privacy.',
        'terms' => 'terms and conditions',
        'privacy' => 'privacy policy',
        'submit' => 'Register account',
        'have_account' => 'Already have an account?',
        'log_in' => 'Log in',
    ],

    'forgot' => [
        'heading' => [
            'partner' => 'Partner forgot password',
            'admin' => 'Admin forgot password',
            'supplier' => 'Vendor forgot password',
        ],
        'description' => 'Enter your email to receive a password reset link.',
        'email' => 'Email address',
        'submit' => 'Email password reset link',
        'back' => 'Back to login',
    ],

    'reset' => [
        'title' => 'Reset password',
        'description' => 'Enter your new password.',
        'email' => 'Email',
        'password' => 'Password',
        'password_confirmation' => 'Confirm password',
        'submit' => 'Reset password',
    ],

    'confirm' => [
        'title' => 'Confirm password',
        'description' => 'Enter your password to continue.',
        'passkey' => 'Confirm with passkey',
        'passkey_loading' => 'Confirming...',
        'separator' => 'or',
        'password' => 'Password',
        'submit' => 'Confirm password',
        'go_back' => 'Go back',
    ],

    'two_factor' => [
        'title' => 'Two-factor authentication',
        'code_title' => 'Authentication code',
        'code' => 'Code',
        'code_description' => 'Enter the 6-digit code from your authenticator app.',
        'code_toggle' => 'Use a recovery code',
        'recovery_title' => 'Recovery code',
        'recovery_description' => 'Enter one of your emergency recovery codes.',
        'recovery_toggle' => 'Use an authentication code',
        'recovery_placeholder' => 'Enter recovery code',
        'submit' => 'Continue',
    ],

    // One screen: the email address, then the mobile number (D152).
    'verify' => [
        'email_title' => 'Verify your email',
        'mobile_title' => 'Verify your mobile number',
        'link_sent' => 'We sent a verification link to :contact. Open it to verify your email.',
        'code_sent' => 'We sent a code to :contact.',
        'sending_email' => 'Sending an email to :contact…',
        'sending' => 'Sending a code to :contact…',
        'enter_code' => 'Enter verification code',
        'code' => 'Verification code',
        'submit' => 'Verify',
        'undelivered' => 'We could not send the email. Send it again.',
        'text_not_sent' => 'We could not send the text. Try again in a moment.',
        'not_sent' => 'Nothing was sent to :contact yet.',
        'change_email' => 'Change email',
        'change_number' => 'Change number',
        'mobile' => 'Mobile number',
        'send_code' => 'Send code',
        'cancel' => 'Cancel',
        'sign_out' => 'Sign out',
        'too_many' => 'Too many codes were sent. Try again in :minutes minutes.',
        'verifying' => 'Verifying your email…',
        'link_expired' => 'That link has expired. Use the code, or send a new one.',
        'link_expired_sign_in' => 'That link has expired. Log in to get a new one.',
        'link_used' => 'Your email is verified. Log in to continue.',
        'refused' => [
            'expired' => 'Your registration ran out of time. Please register again.',
            'email_taken' => 'This email already has an account. Log in instead.',
            'mobile_taken' => 'This mobile number already has an account. Use another number.',
        ],
        'mail' => [
            'subject' => 'Verify your email for Banij',
            'greeting' => 'Verify your email',
            'link' => 'Press the button to verify this email address.',
            'action' => 'Verify email',
            'code' => 'Or choose “Enter verification code” in Banij and type this code:',
            'expires' => 'Both work for :minutes minutes, until you use one of them. Never share the code with anyone.',
            'not_you' => 'If you did not register with Banij, ignore this email.',
        ],
    ],
];
