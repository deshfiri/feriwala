<?php

/*
 * The Platform fee (D140): Banij's share of what a sale's products come to.
 */
return [

    'categories' => [
        'partner_cod' => 'পার্টনার সেলিং, ক্যাশ অন ডেলিভারি',
        'partner_online' => 'পার্টনার সেলিং, অনলাইনে পরিশোধিত',
    ],

    // Admin → Settings → Payments.
    'settings' => [
        'title' => 'প্ল্যাটফর্ম ফি',
        'description' => 'ছাড়ের পর পণ্যের দামের একটি অংশ। নতুন হার পেমেন্টের অপেক্ষায় থাকা অর্ডারেও প্রযোজ্য।',
        'off' => 'বন্ধ',
        'example' => ':products পণ্যে :fee',
        'percent' => 'হার (%)',
        'switch' => 'প্ল্যাটফর্ম ফি নিন: :category',
        'percent_invalid' => '০ থেকে :max এর মধ্যে হার লিখুন, দশমিকের পর সর্বোচ্চ দুই ঘর।',
        'saved' => 'প্ল্যাটফর্ম ফি সংরক্ষিত হয়েছে।',
        'history' => 'পরিবর্তনের ইতিহাস',
        'started_at' => 'শুরুর হার :rate',
        'started_off' => 'শুরুতে বন্ধ ছিল',
    ],

    // A wallet's history.
    'ledger' => [
        'returned' => 'অর্ডার :order এর প্ল্যাটফর্ম ফি ফেরত',
        'returned_reason' => 'অর্ডার :order এর পণ্য ফেরত এসেছে, তাই সেগুলোর প্ল্যাটফর্ম ফিও ফেরত দেওয়া হলো।',
    ],
];
