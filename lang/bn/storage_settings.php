<?php

return [
    'title' => 'স্টোরেজ (Cloudflare R2)',
    'description' => 'R2 চালু হলে আপলোড যেখানে থাকে। সেভ করার পর ক্রেডেনশিয়াল আর দেখানো হয় না।',
    'nav' => 'স্টোরেজ সেটিংস',

    'status_title' => 'অবস্থা',
    'state' => [
        'enabled' => 'চালু আছে',
        'configured' => 'কনফিগার করা হয়েছে, চালু হয়নি',
        'not_configured' => 'কনফিগার করা হয়নি',
    ],

    'not_set' => 'সেট করা হয়নি',
    'set' => 'সংরক্ষিত',
    'blank_keeps_existing' => 'খালি রাখলে আগেরটি থাকবে।',

    'fields' => [
        'account_id' => 'অ্যাকাউন্ট আইডি',
        'access_key_id' => 'অ্যাক্সেস কী আইডি',
        'secret_access_key' => 'সিক্রেট অ্যাক্সেস কী',
        'bucket' => 'বাকেট',
        'endpoint' => 'এন্ডপয়েন্ট',
        'region' => 'রিজিয়ন',
        'public_domain' => 'পাবলিক ডোমেইন',
        'default_visibility' => 'ডিফল্ট ভিজিবিলিটি',
        'signed_url_expiry_minutes' => 'সাইন করা URL-এর মেয়াদ (মিনিট)',
    ],

    'public_domain_help' => 'শুধু পাবলিক ভিজিবিলিটির ফাইলের জন্য ব্যবহৃত হয়। এখনো সেট না থাকলে ফাঁকা রাখুন।',
    'signed_url_expiry_help' => 'প্রাইভেট ফাইলের সাইন করা লিঙ্ক কতক্ষণ কার্যকর থাকবে।',

    'visibility' => [
        'private' => 'প্রাইভেট (শুধু সাইন করা লিঙ্ক)',
        'public' => 'পাবলিক',
    ],

    'credentials_title' => 'ক্রেডেনশিয়াল',
    'credentials_description' => 'সেভের আগে পরীক্ষা হয়। ব্যর্থ হলে কিছুই বদলায় না।',

    'reason' => 'কারণ',
    'reason_placeholder' => 'এই পরিবর্তন কেন করা হচ্ছে',

    'test_connection' => 'সংযোগ পরীক্ষা করুন',
    'testing' => 'পরীক্ষা চলছে…',
    'test_succeeded' => 'বাকেটের সাথে সফলভাবে সংযোগ হয়েছে।',
    'test_failed_generic' => 'এই সেটিংস দিয়ে R2-এ পৌঁছানো যায়নি।',

    'enable' => 'চালু করুন',
    'disable' => 'বন্ধ করুন',

    'saved' => 'স্টোরেজ সেটিংস সংরক্ষিত হয়েছে।',
    'enabled' => 'Cloudflare R2 চালু করা হয়েছে।',
    'disabled' => 'Cloudflare R2 বন্ধ করা হয়েছে।',

    // Where every uploaded file is today (2026-12-17).
    'files' => [
        'title' => 'ফাইলগুলো কোথায় রাখা আছে',
        'description' => 'প্রাইভেট ফাইল সবসময় বণিজের মাধ্যমে খোলে, আগে যাচাই হয় কে চাইছেন।',
        'all_on_r2' => 'সব Cloudflare R2-তে',
        'some_on_server' => ':countটি এখনও এই সার্ভারে',
        'on_r2' => 'Cloudflare R2-তে :countটি',
        'on_server' => 'এই সার্ভারে :countটি',
        'total' => 'সব ফাইল',
        'kinds' => [
            'product_media' => 'পণ্যের ছবি',
            'supplier_listing_media' => 'ভেন্ডরের পণ্যের ছবি',
            'kyc_documents' => 'পার্টনারের যাচাইয়ের কাগজপত্র',
            'supplier_kyc_documents' => 'ভেন্ডরের যাচাইয়ের কাগজপত্র',
            'support_files' => 'সাপোর্ট টিকিটের ফাইল',
            'other_files' => 'লোগো, ব্যানার, কেস ও বাকি সব',
        ],
        'moves_itself' => 'বণিজ প্রতি ঘণ্টায় এগুলো Cloudflare R2-তে সরায়।',
        'copies' => 'এই সার্ভারে রয়ে যাওয়া কপি: :count। শেষ দেখা হয়েছে :time।',
    ],
];
