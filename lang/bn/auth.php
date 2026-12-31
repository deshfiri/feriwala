<?php

/*
 * Bangla authentication messages and the sign-in, registration and recovery
 * screens (§6).
 *
 * The first three lines matter more than most: they are the only thing a person
 * sees when they cannot get in, and someone locked out by a message they cannot
 * read has no way to tell "wrong password" from "wait a moment" — so they keep
 * trying, which is precisely what the wait exists to stop.
 *
 * `failed` says the credentials do not match, and deliberately not which half of
 * them. Naming the email would turn the sign-in form into a way of asking
 * whether an address has an account here.
 */

return [
    'failed' => 'এই তথ্য আমাদের রেকর্ডের সঙ্গে মেলেনি।',

    'password' => 'পাসওয়ার্ডটি সঠিক নয়।',

    'throttle' => 'অনেকবার চেষ্টা করা হয়েছে। :seconds সেকেন্ড পর আবার চেষ্টা করুন।',

    // For a page left open since before signing in.
    'already_signed_in' => 'আপনি ইতিমধ্যে সাইন ইন করা আছেন। চালিয়ে যেতে পেজটি রিফ্রেশ করুন।',

    'login' => [
        // One screen for all three panels; the heading is what tells them apart.
        'heading' => [
            'partner' => 'পার্টনার লগইন',
            'admin' => 'অ্যাডমিন লগইন',
            'supplier' => 'ভেন্ডর লগইন',
        ],
        'intro' => 'আপনার ওয়ার্কস্পেসে প্রবেশ করে ব্যবসা পরিচালনা চালিয়ে যান।',
        'passkey' => 'পাসকী দিয়ে সাইন ইন করুন',
        'passkey_loading' => 'সাইন ইন হচ্ছে...',
        'separator' => 'অথবা',
        'email' => 'ইমেইল ঠিকানা',
        'email_placeholder' => 'email@example.com',
        'password' => 'পাসওয়ার্ড',
        'password_placeholder' => 'আপনার পাসওয়ার্ড লিখুন',
        'forgot' => 'পাসওয়ার্ড ভুলে গেছেন?',
        'remember' => 'আমাকে মনে রাখুন',
        'submit' => 'সাইন ইন',
        'submitting' => 'সাইন ইন হচ্ছে...',
        'new_here' => 'বণিজে নতুন?',
        'create_account' => 'অ্যাকাউন্ট রেজিস্টার করুন',
        // Where the Partner's sign-up link is: these accounts are opened for people.
        'admin_access' => 'টিমে নতুন? একজন অ্যাডমিনকে বলুন।',
        'supplier_access' => 'নতুন ভেন্ডর? বণিজ অ্যাকাউন্ট রেজিস্টার করে দেবে।',
    ],

    'showcase' => [
        'eyebrow' => 'একটি সংযুক্ত ওয়ার্কস্পেস',
        'heading' => 'আপনার ব্যবসা চালান',
        'heading_muted' => 'আরও নিয়ন্ত্রণের সঙ্গে।',
        'description' => 'একটি সংযুক্ত ওয়ার্কস্পেস থেকে অর্ডার ট্র্যাক করুন, পারফরম্যান্স দেখুন এবং প্রতিদিনের কাজ পরিচালনা করুন।',
        'overview' => 'সারসংক্ষেপ',
        'dashboard' => 'ব্যবসার ড্যাশবোর্ড',
        'this_month' => 'এই মাসে',
        'orders' => 'অর্ডার',
        'orders_change' => 'এই মাসে +১২.৫%',
        'revenue' => 'আয়',
        'total_revenue' => 'মোট আয়',
        'customers' => 'গ্রাহক',
        'active_customers' => 'সক্রিয় গ্রাহক',
        'sales_overview' => 'বিক্রয়ের সারসংক্ষেপ',
        'performance' => 'সময়ের সঙ্গে পারফরম্যান্স',
        'trust' => 'আপনার ব্যবসা এগিয়ে রাখতে তৈরি।',
    ],

    'register' => [
        'title' => 'রেজিস্টার',
        'layout_title' => 'অ্যাকাউন্ট রেজিস্টার করুন',
        'layout_description' => 'অ্যাকাউন্ট রেজিস্টার করতে আপনার তথ্য দিন।',
        'name' => 'পূর্ণ আইনি নাম',
        'name_placeholder' => 'পরিচয়পত্র অনুযায়ী নাম',
        'email' => 'ইমেইল ঠিকানা',
        'mobile' => 'মোবাইল নম্বর',
        'password' => 'পাসওয়ার্ড',
        'password_placeholder' => 'পাসওয়ার্ড',
        'password_confirmation' => 'পাসওয়ার্ড নিশ্চিত করুন',
        'password_confirmation_placeholder' => 'পাসওয়ার্ড নিশ্চিত করুন',
        'optional_legend' => 'ঐচ্ছিক — পরে যোগ করতে পারবেন',
        'date_of_birth' => 'জন্ম তারিখ',
        'gender' => 'লিঙ্গ',
        'gender_unspecified' => 'উল্লেখ করা হয়নি',
        'country' => 'বসবাসের দেশ',
        'nationality' => 'জাতীয়তা',
        'nationality_placeholder' => 'বাংলাদেশি',
        'agree' => 'অ্যাকাউন্ট রেজিস্টার করলে আপনি :terms ও :privacy মেনে নিচ্ছেন।',
        'terms' => 'শর্তাবলি',
        'privacy' => 'গোপনীয়তা নীতি',
        'submit' => 'অ্যাকাউন্ট রেজিস্টার করুন',
        'have_account' => 'ইতিমধ্যে অ্যাকাউন্ট আছে?',
        'log_in' => 'লগইন করুন',
    ],

    'forgot' => [
        'heading' => [
            'partner' => 'পার্টনার পাসওয়ার্ড ভুলে গেছেন',
            'admin' => 'অ্যাডমিন পাসওয়ার্ড ভুলে গেছেন',
            'supplier' => 'ভেন্ডর পাসওয়ার্ড ভুলে গেছেন',
        ],
        'description' => 'পাসওয়ার্ড রিসেট লিংক পেতে আপনার ইমেইল দিন।',
        'email' => 'ইমেইল ঠিকানা',
        'submit' => 'পাসওয়ার্ড রিসেট লিংক পাঠান',
        'back' => 'লগইনে ফিরে যান',
    ],

    'reset' => [
        'title' => 'পাসওয়ার্ড রিসেট',
        'description' => 'আপনার নতুন পাসওয়ার্ড দিন।',
        'email' => 'ইমেইল',
        'password' => 'পাসওয়ার্ড',
        'password_confirmation' => 'পাসওয়ার্ড নিশ্চিত করুন',
        'submit' => 'পাসওয়ার্ড রিসেট করুন',
    ],

    'confirm' => [
        'title' => 'পাসওয়ার্ড নিশ্চিত করুন',
        'description' => 'এগিয়ে যেতে আপনার পাসওয়ার্ড দিন।',
        'passkey' => 'পাসকী দিয়ে নিশ্চিত করুন',
        'passkey_loading' => 'নিশ্চিত করা হচ্ছে...',
        'separator' => 'অথবা',
        'password' => 'পাসওয়ার্ড',
        'submit' => 'পাসওয়ার্ড নিশ্চিত করুন',
        'go_back' => 'ফিরে যান',
    ],

    'two_factor' => [
        'title' => 'টু-ফ্যাক্টর অথেনটিকেশন',
        'code_title' => 'অথেনটিকেশন কোড',
        'code' => 'কোড',
        'code_description' => 'আপনার অথেনটিকেটর অ্যাপের ৬ সংখ্যার কোডটি লিখুন।',
        'code_toggle' => 'রিকভারি কোড ব্যবহার করুন',
        'recovery_title' => 'রিকভারি কোড',
        'recovery_description' => 'আপনার জরুরি রিকভারি কোডগুলোর একটি লিখুন।',
        'recovery_toggle' => 'অথেনটিকেশন কোড ব্যবহার করুন',
        'recovery_placeholder' => 'রিকভারি কোড লিখুন',
        'submit' => 'চালিয়ে যান',
    ],

    // One screen: the email address, then the mobile number (D152).
    'verify' => [
        'email_title' => 'আপনার ইমেইল যাচাই করুন',
        'mobile_title' => 'আপনার মোবাইল নম্বর যাচাই করুন',
        'link_sent' => ':contact ঠিকানায় একটি যাচাইকরণ লিংক পাঠানো হয়েছে। ইমেইল যাচাই করতে লিংকটি খুলুন।',
        'code_sent' => ':contact-এ একটি কোড পাঠানো হয়েছে।',
        'sending_email' => ':contact ঠিকানায় ইমেইল পাঠানো হচ্ছে…',
        'sending' => ':contact-এ কোড পাঠানো হচ্ছে…',
        'enter_code' => 'যাচাইকরণ কোড লিখুন',
        'code' => 'যাচাইকরণ কোড',
        'submit' => 'যাচাই করুন',
        'undelivered' => 'ইমেইলটি পাঠানো যায়নি। আবার পাঠান।',
        'text_not_sent' => 'মেসেজটি পাঠানো যায়নি। একটু পরে আবার চেষ্টা করুন।',
        'not_sent' => ':contact-এ এখনো কিছু পাঠানো হয়নি।',
        'change_email' => 'ইমেইল পরিবর্তন করুন',
        'change_number' => 'নম্বর পরিবর্তন করুন',
        'mobile' => 'মোবাইল নম্বর',
        'send_code' => 'কোড পাঠান',
        'cancel' => 'বাতিল',
        'sign_out' => 'সাইন আউট',
        'too_many' => 'অনেকবার কোড পাঠানো হয়েছে। :minutes মিনিট পর আবার চেষ্টা করুন।',
        'verifying' => 'আপনার ইমেইল যাচাই করা হচ্ছে…',
        'link_expired' => 'লিংকটির মেয়াদ শেষ। কোডটি ব্যবহার করুন, অথবা নতুন একটি পাঠান।',
        'link_expired_sign_in' => 'লিংকটির মেয়াদ শেষ। নতুন লিংক পেতে লগ ইন করুন।',
        'link_used' => 'আপনার ইমেইল যাচাই হয়েছে। এগিয়ে যেতে লগ ইন করুন।',
        'refused' => [
            'expired' => 'আপনার নিবন্ধনের সময় শেষ হয়ে গেছে। আবার নিবন্ধন করুন।',
            'email_taken' => 'এই ইমেইলে আগে থেকেই একটি অ্যাকাউন্ট আছে। লগ ইন করুন।',
            'mobile_taken' => 'এই মোবাইল নম্বরে আগে থেকেই একটি অ্যাকাউন্ট আছে। অন্য নম্বর দিন।',
        ],
        'mail' => [
            'subject' => 'বণিজের জন্য আপনার ইমেইল যাচাই করুন',
            'greeting' => 'আপনার ইমেইল যাচাই করুন',
            'link' => 'ইমেইল ঠিকানাটি যাচাই করতে বাটনটি চাপুন।',
            'action' => 'ইমেইল যাচাই করুন',
            'code' => 'অথবা বণিজে “যাচাইকরণ কোড লিখুন” চেপে এই কোডটি লিখুন:',
            'expires' => 'দুটিই :minutes মিনিট কাজ করবে, যতক্ষণ না একটি ব্যবহার করছেন। কোডটি কাউকে দেবেন না।',
            'not_you' => 'আপনি বণিজে নিবন্ধন না করে থাকলে ইমেইলটি উপেক্ষা করুন।',
        ],
    ],
];
