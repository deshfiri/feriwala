<?php

// What a staff member is told when a Super Admin changes their login (D107).
return [
    'fields' => [
        'name' => 'নাম',
        'email' => 'ইমেইল',
        'mobile' => 'মোবাইল নম্বর',
        'password' => 'পাসওয়ার্ড',
    ],
    'mail' => [
        'subject' => 'আপনার বণিজ স্টাফ লগইন বদলানো হয়েছে',
        'changed' => 'একজন সুপার অ্যাডমিন আপনার :what বদলেছেন।',
        'signed_out' => 'সব জায়গা থেকে আপনাকে সাইন আউট করা হয়েছে। নতুন পাসওয়ার্ড দিয়ে আবার সাইন ইন করুন।',
        'not_you' => 'এটা আশা না করলে আপনার সুপার অ্যাডমিনের সাথে যোগাযোগ করুন।',
    ],
];
