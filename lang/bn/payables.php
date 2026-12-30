<?php

/*
 * What a Partner owes Banij: because a sale on their store came to less than the
 * product's wholesale price (D72), or a due Banij added by hand (D122).
 */
return [
    'title' => 'বকেয়া পাওনা',
    'description' => 'বণিজ আপনার কাছে যা পাবে। ওয়ালেটে টাকা এলে পুরোনোটি থেকে আগে কাটা হয়।',
    'admin_title' => 'পার্টনারের বকেয়া',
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
        'increased' => 'বণিজ বাড়িয়েছে',
        'amount' => 'পরিমাণ',
        'reversed_staff' => 'কমানো, ফেরত বা বাতিল',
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
    'empty_filtered' => 'আপনার ফিল্টারের সঙ্গে কোনো রেকর্ড মেলেনি।',

    'reason_title' => 'কেন এটি বকেয়া',
    'reason_body' => 'হোলসেল দামের কমে বিক্রি হয়েছে, তাই পার্থক্যটি বণিজ দিয়েছে।',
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
        'increased_by_staff' => 'বণিজ বাড়িয়েছে',
        'returned_by_staff' => 'বণিজ ওয়ালেটে ফেরত দিয়েছে',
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
        'manual_returned' => 'বকেয়া :reference ফেরত',
        'adjusted' => 'বণিজ বকেয়া :reference বদলেছে, ফেরত',
    ],

    'manual' => [
        'label' => 'বণিজের যোগ করা বকেয়া',
        'by_banij' => 'বণিজ',
        'reason_title' => 'কেন এটি বকেয়া',

        'add_button' => 'বকেয়া যোগ করুন',
        'add_title' => 'একটি বকেয়া যোগ করুন',
        'add_description' => 'পার্টনারের ওয়ালেট থেকে এখনই কাটা হয়, বাকিটা পরে আসা টাকা থেকে।',
        'partner' => 'পার্টনার',
        'partner_placeholder' => 'একজন পার্টনার বেছে নিন',
        'partners_loading' => 'পার্টনারদের তালিকা আসছে',
        'amount' => 'পরিমাণ',
        'reason' => 'কারণ',
        'reason_help' => 'পার্টনার এটি দেখবেন।',
        'staff_reference' => 'রেফারেন্স',
        'submit' => 'বকেয়া যোগ করুন',

        'errors' => [
            'partner' => 'একজন পার্টনার বেছে নিন।',
            'amount' => 'শূন্যের বেশি একটি পরিমাণ লিখুন।',
        ],

        'flash' => [
            'added' => ':amount-এর বকেয়া :reference যোগ হয়েছে।',
        ],
    ],

    'adjust' => [
        'button' => 'পরিমাণ বদলান',
        'title' => 'পরিমাণ বদলান',
        'description' => 'বেশি হলে টাকা এলে কাটা হয়। অতিরিক্ত পরিশোধ ওয়ালেটে ফেরত যায়।',
        'cancel_button' => 'বকেয়া বাতিল করুন',
        'cancel_title' => 'এই বকেয়া বাতিল করুন',
        'cancel_description' => 'পরিশোধিত সব টাকা ওয়ালেটে ফেরত যায়। এটি আর বদলানো যায় না।',
        'cancel_submit' => 'বকেয়া বাতিল করুন',
        'submit' => 'পরিমাণ বদলান',
        'confirm' => 'এই বকেয়া :amount করবেন?',
        'confirm_refund' => ':refund পার্টনারের ওয়ালেটে ফেরত যাবে।',
        'confirm_cancel' => ':reference বাতিল করবেন?',
        'now' => 'এখন',
        'amount' => 'পরিমাণ',
        'new_amount' => 'নতুন পরিমাণ',
        'paid' => 'পরিশোধিত',
        'outstanding' => 'বাকি',
        'reason' => 'কারণ',
        'reason_help' => 'পার্টনার এটি দেখবেন।',
        'breakdown' => 'এতে যা হবে',
        'breakdown_wait' => 'হিসাব করা হচ্ছে…',
        'change' => 'পরিবর্তন',
        'to_collect' => 'আদায়ের জন্য যোগ হবে',
        'let_go' => 'আর বকেয়া থাকবে না',
        'refund' => 'ওয়ালেটে ফেরত',
        'outstanding_after' => 'এরপর বাকি',
        'status_after' => 'এরপর অবস্থা',
        'zero_status' => 'শূন্য করা হয়েছে',
        'errors' => [
            'amount' => 'শূন্য বা তার বেশি লিখুন।',
            'same' => 'এটি এখন :amount-ই আছে।',
            'cancelled' => 'এই বকেয়া বাতিল হয়েছে, আর বদলানো যাবে না।',
            'used' => 'এই ফর্মটি আগেই ব্যবহার হয়েছে। আবার খুলুন।',
        ],
        'flash' => [
            'adjusted' => 'বকেয়া এখন :amount।',
            'adjusted_refunded' => 'বকেয়া এখন :amount। :refund ওয়ালেটে ফেরত গেছে।',
            'cancelled' => 'বকেয়া বাতিল হয়েছে। :refund ওয়ালেটে ফেরত গেছে।',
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
