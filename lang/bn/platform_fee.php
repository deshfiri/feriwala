<?php

/*
 * The Platform fee (D140): Banij's share of what a sale's products come to.
 */
return [

    'categories' => [
        'partner_cod' => 'পার্টনার সেলিং, ক্যাশ অন ডেলিভারি',
        'partner_online' => 'পার্টনার সেলিং, অনলাইনে পরিশোধিত',
        'wholesale' => 'পাইকারি কেনাকাটা',
        'vendor' => 'ভেন্ডর',
    ],

    // Among an order's charges, on every page and its invoice.
    'line' => 'প্ল্যাটফর্ম ফি (:percent%)',
    // In a payment or a refund that is partly the fee.
    'included' => 'এর মধ্যে প্ল্যাটফর্ম ফি',

    // Admin → Settings → Payments.
    'settings' => [
        'title' => 'প্ল্যাটফর্ম ফি',
        'description' => 'শুধু পণ্যের ওপর, ছাড় বাদ দিয়ে হিসাব করা হয়। নতুন হার এখনো পরিশোধ না হওয়া অর্ডার ও ভেন্ডর পাওনাতেও প্রযোজ্য।',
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

    // A vendor's wallet, entry by entry.
    'vendor_ledger' => [
        'charged' => 'প্ল্যাটফর্ম ফি',
        'given_back' => 'প্ল্যাটফর্ম ফি ফেরত',
    ],
];
