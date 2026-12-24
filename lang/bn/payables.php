<?php

/*
 * What a Partner owes Banij: because a sale on their store came to less than the
 * product's wholesale price (D72), or a due Banij added by hand (D122).
 */
return [
    'title' => 'বকেয়া পাওনা',
    'description' => 'বণিজ আপনার কাছে যা পাবে। ওয়ালেটে টাকা এলে পুরোনোটি থেকে আগে কাটা হয়।',
    'admin_title' => 'পার্টনারের বকেয়া',
    'admin_description' => 'পার্টনারদের কাছে বণিজের যা পাওনা, এবং তাদের ওয়ালেট থেকে কত আদায় হয়েছে।',
    'nav' => 'বকেয়া',

    'totals' => [
        'original' => 'মোট বকেয়া',
        'outstanding' => 'বাকি বকেয়া',
        'recovered' => 'আদায় হয়েছে',
        'reversed' => 'বাতিল বা ফেরত',
        'open' => 'খোলা রেকর্ড',
    ],

    'fields' => [
        'reference' => 'রেফারেন্স',
        'partner' => 'পার্টনার',
        'order' => 'অর্ডার',
        'for' => 'কীসের জন্য',
        'reason' => 'কারণ',
        'staff_reference' => 'রেফারেন্স',
        'added_by' => 'যোগ করেছেন',
        'product' => 'পণ্য',
        'variant' => 'ধরন',
        'quantity' => 'পরিমাণ',
        'selling_price' => 'বিক্রয় মূল্য',
        'wholesale_price' => 'হোলসেল দাম',
        'wholesale_when_sold' => 'বিক্রির সময়ের হোলসেল দাম',
        'sold_for' => 'বিক্রি হয়েছে',
        'wholesale_total' => 'মোট হোলসেল দাম',
        'shortfall' => 'ঘাটতি',
        'original' => 'মূল পরিমাণ',
        'recovered' => 'আদায়',
        'reversed' => 'বাতিল',
        'remaining' => 'বাকি',
        'status' => 'অবস্থা',
        'created_at' => 'তৈরি',
        'settled_at' => 'পরিশোধ',
        'reversed_at' => 'বাতিলের তারিখ',
        'transaction' => 'ওয়ালেট লেনদেন',
        'from' => 'থেকে',
        'to' => 'পর্যন্ত',
    ],

    'search_staff' => 'পার্টনার, অর্ডার, রেফারেন্স বা লেনদেন খুঁজুন',
    'search_partner' => 'অর্ডার, রেফারেন্স বা লেনদেন খুঁজুন',
    'all_statuses' => 'সব অবস্থা',
    'more_products' => 'এবং আরও :countটি',
    'each' => 'প্রতিটি :price',
    'view' => 'দেখুন',
    'back' => 'বকেয়ার তালিকায় ফিরুন',
    'back_to_wallet' => 'ওয়ালেটে ফিরুন',
    'summary_title' => 'সারাংশ',
    'empty' => 'কোনো বকেয়া নেই',
    'empty_body' => 'বণিজের কাছে আপনার কোনো বকেয়া থাকলে তা এখানে দেখা যাবে।',
    'empty_filtered' => 'আপনার ফিল্টারের সঙ্গে কোনো রেকর্ড মেলেনি।',

    'reason_title' => 'কেন এটি বকেয়া',
    'reason_body' => 'মুনাফা দেওয়ার সময় যে হোলসেল দাম প্রযোজ্য ছিল, অর্ডারটি তার কমে বিক্রি হয়েছে। পার্থক্যটি বানিজ দিয়েছে, তাই তা ফেরত দিতে হবে।',
    'breakdown' => [
        'below_wholesale' => 'হোলসেল দামের কম',
        'fees' => 'ক্যাশ অন ডেলিভারি বা গেটওয়ে চার্জ',
        'earned' => 'অন্য পণ্যে আয়',
        'total' => 'এই অর্ডারের জন্য বকেয়া',
    ],

    'history_title' => 'আদায়ের ইতিহাস',
    'history_empty' => 'এখনো কিছু কাটা হয়নি।',
    'entries' => [
        'recovered_automatic' => 'ওয়ালেট থেকে কাটা হয়েছে',
        'recovered_by_partner' => 'পার্টনার ওয়ালেট থেকে পরিশোধ করেছেন',
        'returned' => 'ওয়ালেটে ফেরত দেওয়া হয়েছে',
        'reversed' => 'আর বকেয়া নেই',
        'reversed_by_staff' => 'বণিজ কমিয়েছে',
    ],
    'by' => 'করেছেন :name',

    'settle' => [
        'button' => 'বকেয়া পরিশোধ করুন',
        'title' => 'আপনার বকেয়া পরিশোধ করুন',
        'body' => 'আপনার বকেয়া :amount। কীভাবে দেবেন তা বেছে নিন।',
        'wallet' => 'ওয়ালেট থেকে দিন',
        'wallet_full' => 'আপনার ওয়ালেট থেকে :amount কাটা হবে।',
        'wallet_part' => 'এখন আপনার ওয়ালেট থেকে :amount কাটা হবে। টাকা যোগ না করা পর্যন্ত বাকিটা বকেয়া থাকবে।',
        'wallet_empty' => 'এই মুহূর্তে আপনার ওয়ালেটে খরচ করার মতো টাকা নেই।',
        'online' => 'অনলাইনে দিন',
        'online_body' => 'আপনার ওয়ালেটে :amount যোগ করুন। পেমেন্ট এলেই সেখান থেকে বকেয়া কাটা হবে।',
        'pay_wallet' => ':amount দিন',
        'pay_online' => 'পেমেন্টে যান',
    ],

    'wallet_notice' => [
        'title' => 'আপনার বকেয়া :amount',
        'body' => 'কিছু বিক্রি হোলসেল দামের কমে হয়েছে। ওয়ালেটে টাকা এলে তা কাটা হয়।',
        'top_up_body' => 'পুরোটা পরিশোধ করতে :amount যোগ করুন। পেমেন্ট এলেই তা কাটা হবে।',
        'top_up_body_with_charges' => 'পুরোটা পরিশোধ করতে :amount যোগ করুন, এর মধ্যে ডেলিভারি ও রিটার্ন চার্জের বকেয়াও আছে। পেমেন্ট এলেই তা কাটা হবে।',
        'left' => 'এখনো :amount বকেয়া আছে।',
        'view' => 'কী বকেয়া তা দেখুন',
    ],

    'reasons' => [
        'cancelled' => 'অর্ডার :order বাতিল হয়েছে।',
        'returned' => 'অর্ডার :order-এর পণ্য ফেরত এসেছে।',
    ],

    'ledger' => [
        'recovered' => 'হোলসেল দামের ঘাটতি :reference, অর্ডার :order',
        'returned' => 'হোলসেল দামের ঘাটতি :reference ফেরত, অর্ডার :order',
        'manual_recovered' => 'বকেয়া :reference',
    ],

    'manual' => [
        'label' => 'বণিজের যোগ করা বকেয়া',
        'by_banij' => 'বণিজ',
        'cancelled_status' => 'বাতিল',
        'reversed' => 'কমানো বা বাতিল',
        'closed_status' => 'বন্ধ',
        'reason_title' => 'কেন এটি বকেয়া',

        'add_button' => 'বকেয়া যোগ করুন',
        'add_title' => 'একটি বকেয়া যোগ করুন',
        'add_description' => 'পার্টনারের ওয়ালেটে টাকা থাকলে এখনই কাটা হবে, না থাকলে পরিশোধ না হওয়া পর্যন্ত পরে আসা টাকা থেকে কাটা হবে।',
        'partner' => 'পার্টনার',
        'partner_placeholder' => 'একজন পার্টনার বেছে নিন',
        'partners_loading' => 'পার্টনারদের তালিকা আসছে',
        'amount' => 'পরিমাণ',
        'reason' => 'কারণ',
        'reason_help' => 'পার্টনার এটি দেখবেন।',
        'staff_reference' => 'রেফারেন্স',
        'staff_reference_help' => 'ঐচ্ছিক। যেমন একটি ইনভয়েস বা কেস নম্বর।',
        'submit' => 'বকেয়া যোগ করুন',

        'lower_button' => 'পরিমাণ কমান',
        'lower_title' => 'এই বকেয়া কমান',
        'lower_description' => 'এখন বকেয়া: :amount। যা আগে কাটা হয়েছে তা কাটাই থাকবে।',
        'remaining' => 'নতুন বকেয়া',
        'lower_submit' => 'বকেয়া কমান',

        'cancel_button' => 'বকেয়া বাতিল করুন',
        'cancel_title' => 'এই বকেয়া বাতিল করুন',
        'cancel_description' => ':amount আর বকেয়া থাকবে না। যা আগে কাটা হয়েছে তা কাটাই থাকবে।',
        'cancel_submit' => 'বকেয়া বাতিল করুন',

        'errors' => [
            'partner' => 'একজন পার্টনার বেছে নিন।',
            'amount' => 'শূন্যের বেশি একটি পরিমাণ লিখুন।',
            'not_manual' => 'শুধু বণিজের যোগ করা বকেয়া বদলানো যায়।',
            'nothing_owed' => 'এই বকেয়ার আর কিছু বাকি নেই।',
            'not_less' => ':amount-এর কম লিখুন।',
            'use_cancel' => 'কিছুই বকেয়া না রাখতে বকেয়াটি বাতিল করুন।',
        ],

        'flash' => [
            'added' => ':amount-এর বকেয়া :reference যোগ হয়েছে।',
            'lowered' => 'বকেয়া এখন :amount।',
            'cancelled' => ':amount আর বকেয়া নেই।',
        ],
    ],

    'pay_now' => 'এখনই পরিশোধ করুন',
    'owed_label' => 'বকেয়া পরিমাণ',

    'errors' => [
        'nothing_owed' => 'আর কিছু বকেয়া নেই।',
        'wallet_empty' => 'এই মুহূর্তে আপনার ওয়ালেটে খরচ করার মতো টাকা নেই। পরিশোধ করতে টাকা যোগ করুন।',
        'pay_failed' => 'পেমেন্ট শুরু করা যায়নি। আবার চেষ্টা করুন।',
    ],

    'flash' => [
        'paid' => 'আপনার ওয়ালেট থেকে :amount পরিশোধ হয়েছে।',
        'nothing_owed' => 'বণিজের কাছে আপনার কোনো বকেয়া নেই।',
    ],
];
