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

    // Admin → Finance → Platform fees.
    'report' => [
        'title' => 'প্ল্যাটফর্ম ফি',
        'description' => 'প্ল্যাটফর্ম ফি থেকে কত আদায় হয়েছে, কত ফেরত গেছে এবং কত আদায় বাকি।',
        'collected' => 'আদায় হয়েছে',
        'refunded' => 'ফেরত দেওয়া হয়েছে',
        'net' => 'নিট',
        'pending' => 'আদায় বাকি (আনুমানিক)',
        'by_category' => 'ক্যাটাগরি অনুযায়ী',
        'category' => 'ক্যাটাগরি',
        'total' => 'মোট',
        'records' => 'প্ল্যাটফর্ম ফির রেকর্ড',
        'columns' => [
            'on' => 'অর্ডার বা পাওনা',
            'charged' => 'যিনি দিয়েছেন',
            'products' => 'পণ্য',
            'percent' => 'হার',
            'amount' => 'প্ল্যাটফর্ম ফি',
            'type' => 'রেকর্ড',
            'transaction' => 'লেনদেন',
        ],
        'filters' => [
            'title' => 'রিপোর্ট ফিল্টার',
            'charged' => 'পার্টনার বা ভেন্ডর',
            'everyone' => 'সব পার্টনার ও ভেন্ডর',
            'clear' => 'পার্টনার বা ভেন্ডর মুছুন',
            'partner' => 'পার্টনার',
            'vendor' => 'ভেন্ডর',
            'categories' => 'সব ক্যাটাগরি',
            'method' => 'পেমেন্টের ধরন',
            'methods' => 'সব ধরনের পেমেন্ট',
            'stage' => 'অর্ডারের অবস্থা',
            'stages' => 'সব অবস্থার অর্ডার',
            'types' => 'সব রেকর্ড',
        ],
        'types' => [
            'collected' => 'আদায় হয়েছে',
            'refunded' => 'ফেরত',
            'pending' => 'আদায় বাকি',
        ],
        'methods' => [
            'cod' => 'ক্যাশ অন ডেলিভারি',
            'online' => 'অনলাইনে পরিশোধিত',
            'wallet' => 'বণিজ ওয়ালেট',
            'wallet_online' => 'ওয়ালেট ও অনলাইন',
        ],
        // Why it was not simply taken as the order or the payable was paid.
        'causes' => [
            'changed' => 'অর্ডার বদলেছে',
            'returned' => 'পণ্য ফেরত এসেছে',
            'cancelled' => 'অর্ডার বাতিল হয়েছে',
            'reopened' => 'আবার হিসাব হবে',
            'exchanged' => 'এক্সচেঞ্জ',
            'receivable' => 'পার্টনারের নিজের গেটওয়ে',
        ],
        'search' => 'অর্ডার, পার্টনার বা ভেন্ডর খুঁজুন',
        'empty' => 'এখনো কোনো প্ল্যাটফর্ম ফি নেই',
        'empty_body' => 'কোনো অর্ডার বা ভেন্ডর পাওনায় ফি ধরা হলে এখানে দেখা যাবে।',
        'empty_filtered' => 'এই ফিল্টারে কিছু পাওয়া যায়নি',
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
