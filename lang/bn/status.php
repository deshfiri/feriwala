<?php

return [
    'delivery_area' => [
        'inside_dhaka' => 'ঢাকার ভেতরে',
        'sub_dhaka' => 'সাব-ঢাকা',
        'outside_dhaka' => 'ঢাকার বাইরে',
    ],
    'announcement' => [
        'draft' => 'খসড়া',
        'scheduled' => 'সময় ঠিক করা',
        'sending' => 'পাঠানো হচ্ছে',
        'sent' => 'পাঠানো হয়েছে',
        'archived' => 'আর্কাইভ',
    ],
    'announcement_kind' => [
        'announcement' => 'ঘোষণা',
        'notice' => 'গুরুত্বপূর্ণ নোটিশ',
        'general' => 'সাধারণ নোটিফিকেশন',
    ],
    'account' => [
        'registered' => 'নিবন্ধিত',
        'mobile_verification_pending' => 'মোবাইল যাচাইয়ের অপেক্ষায়',
        'email_verification_pending' => 'ইমেইল যাচাইয়ের অপেক্ষায়',
        'kyc_pending' => 'কেওয়াইসি অপেক্ষমাণ',
        'kyc_submitted' => 'কেওয়াইসি জমা দেওয়া হয়েছে',
        'kyc_under_review' => 'কেওয়াইসি পর্যালোচনাধীন',
        'kyc_resubmission_required' => 'কেওয়াইসি পুনরায় জমা প্রয়োজন',
        'kyc_approved' => 'কেওয়াইসি অনুমোদিত',
        'kyc_rejected' => 'কেওয়াইসি প্রত্যাখ্যাত',
        'package_selection_pending' => 'প্যাকেজ নির্বাচনের অপেক্ষায়',
        'payment_pending' => 'পেমেন্টের অপেক্ষায়',
        'payment_verification_pending' => 'পেমেন্ট যাচাইয়ের অপেক্ষায়',
        'approval_pending' => 'যাচাইয়ের অপেক্ষায়',
        'active' => 'সক্রিয়',
        'package_renewal_due' => 'প্যাকেজ নবায়ন বাকি',
        'package_expired' => 'প্যাকেজের মেয়াদ শেষ',
        'low_wallet_balance' => 'ওয়ালেটে কম ব্যালেন্স',
        'wallet_topup_required' => 'ওয়ালেটে টাকা যোগ করুন',
        'temporarily_restricted' => 'সাময়িকভাবে সীমিত',
        'temporarily_disabled' => 'সাময়িকভাবে নিষ্ক্রিয়',
        'suspended' => 'স্থগিত',
        'closed' => 'বন্ধ',
    ],

    'order' => [
        'stored' => 'ওয়্যারহাউসে রাখা',
        'draft' => 'খসড়া',
        'new' => 'নতুন',
        'pending_confirmation' => 'নিশ্চিতকরণের অপেক্ষায়',
        'customer_verification_pending' => 'গ্রাহক যাচাইয়ের অপেক্ষায়',
        'confirmed' => 'নিশ্চিত করা হয়েছে',
        'payment_pending' => 'পেমেন্টের অপেক্ষায়',
        'paid' => 'পরিশোধিত',
        'processing' => 'প্রক্রিয়াধীন',
        'stock_reserved' => 'মজুত সংরক্ষিত',
        'ready_for_fulfillment' => 'সরবরাহের জন্য প্রস্তুত',
        'picking' => 'সংগ্রহ চলছে',
        'packing' => 'প্যাকিং চলছে',
        'ready_for_pickup' => 'পিকআপের জন্য প্রস্তুত',
        'courier_assigned' => 'কুরিয়ার নির্ধারিত',
        'shipped' => 'পাঠানো হয়েছে',
        'in_transit' => 'পরিবহনে আছে',
        'delivered' => 'সরবরাহ করা হয়েছে',
        'completed' => 'সম্পন্ন',
        'delivery_failed' => 'সরবরাহ ব্যর্থ',
        'on_hold' => 'স্থগিত রাখা হয়েছে',
        'cancelled' => 'বাতিল',
        'return_requested' => 'ফেরতের অনুরোধ করা হয়েছে',
        'return_approved' => 'ফেরত অনুমোদিত',
        'returning' => 'ফেরত আসছে',
        'returned' => 'ফেরত এসেছে',
        'refund_pending' => 'অর্থ ফেরতের অপেক্ষায়',
        'partially_refunded' => 'আংশিক অর্থ ফেরত দেওয়া হয়েছে',
        'refunded' => 'অর্থ ফেরত দেওয়া হয়েছে',
    ],

    'order_fulfillment' => [
        'pending_review' => 'পর্যালোচনার অপেক্ষায়',
        'source_allocation_pending' => 'উৎস বরাদ্দের অপেক্ষায়',
        'supplier_confirmation_pending' => 'ভেন্ডরের নিশ্চিতকরণের অপেক্ষায়',
        'processing' => 'প্রক্রিয়াধীন',
        'picking' => 'সংগ্রহ চলছে',
        'packing' => 'প্যাকিং চলছে',
        'ready_for_dispatch' => 'প্রেরণের জন্য প্রস্তুত',
        'partially_fulfilled' => 'আংশিক সম্পন্ন',
        'fulfilled' => 'সম্পন্ন',
        'on_hold' => 'স্থগিত রাখা হয়েছে',
        'cancelled' => 'বাতিল',
    ],

    // The one status everybody sees for an order (D50).
    'order_stage' => [
        'stored' => 'ওয়্যারহাউসে রাখা',
        'pending' => 'অপেক্ষমাণ',
        'confirmed' => 'নিশ্চিত',
        'processing' => 'প্রক্রিয়াধীন',
        'packed' => 'প্যাক করা হয়েছে',
        'shipped' => 'পাঠানো হয়েছে',
        'out_for_delivery' => 'ডেলিভারির পথে',
        'delivered' => 'ডেলিভারি হয়েছে',
        'on_hold' => 'স্থগিত',
        'cancelled' => 'বাতিল',
        'delivery_failed' => 'ডেলিভারি ব্যর্থ',
        'partially_delivered' => 'আংশিক ডেলিভারি',
        'returned' => 'ফেরত এসেছে',
        'exchange_requested' => 'এক্সচেঞ্জের অনুরোধ',
        'exchanged' => 'এক্সচেঞ্জ সম্পন্ন',
    ],
    'order_delivery' => [
        'not_shipped' => 'পাঠানো হয়নি',
        'courier_assigned' => 'কুরিয়ার নির্ধারিত',
        'shipped' => 'পাঠানো হয়েছে',
        'in_transit' => 'পরিবহনে আছে',
        'out_for_delivery' => 'সরবরাহের পথে',
        'delivered' => 'সরবরাহ করা হয়েছে',
        'failed_delivery' => 'সরবরাহ ব্যর্থ',
        'return_requested' => 'ফেরতের অনুরোধ করা হয়েছে',
        'returned' => 'ফেরত এসেছে',
        'refunded' => 'অর্থ ফেরত দেওয়া হয়েছে',
        'on_hold' => 'স্থগিত রাখা হয়েছে',
        'cancelled' => 'বাতিল',
        'partially_delivered' => 'আংশিক ডেলিভারি',
    ],

    'order_courier' => [
        'unassigned' => 'কুরিয়ার নির্ধারিত হয়নি',
        'assigned' => 'কুরিয়ার নির্ধারিত',
        'pickup_requested' => 'পিকআপের অনুরোধ করা হয়েছে',
        'picked_up' => 'সংগ্রহ করা হয়েছে',
        'in_transit' => 'পরিবহনে আছে',
        'delivered' => 'সরবরাহ করা হয়েছে',
        'failed_delivery' => 'সরবরাহ ব্যর্থ',
        'returned_to_origin' => 'উৎসে ফেরত পাঠানো হয়েছে',
        'cancelled' => 'বাতিল',
        'out_for_delivery' => 'ডেলিভারির পথে',
        'partially_delivered' => 'আংশিক ডেলিভারি',
    ],

    'payment' => [
        'draft' => 'খসড়া',
        'initiated' => 'শুরু করা হয়েছে',
        'pending' => 'অপেক্ষমাণ',
        'paid' => 'পরিশোধিত',
        'failed' => 'ব্যর্থ',
        'cancelled' => 'বাতিল',
        'refunded' => 'অর্থ ফেরত দেওয়া হয়েছে',
        'partially_refunded' => 'আংশিক অর্থ ফেরত দেওয়া হয়েছে',
        'reconciliation_required' => 'মিলকরণ প্রয়োজন',
    ],

    'website' => [
        'setup_pending' => 'সেটআপের অপেক্ষায়',
        'deposit_pending' => 'জমার অপেক্ষায়',
        'development' => 'তৈরি করা হচ্ছে',
        'api_connection_pending' => 'এপিআই সংযোগের অপেক্ষায়',
        'active' => 'সক্রিয়',
        'low_wallet_balance' => 'ওয়ালেটে কম ব্যালেন্স',
        'grace_period' => 'অতিরিক্ত সময়সীমা',
        'temporarily_disabled' => 'নিষ্ক্রিয়',
        'package_expired' => 'প্যাকেজের মেয়াদ শেষ',
        'domain_renewal_pending' => 'ডোমেইন নবায়নের অপেক্ষায়',
        'hosting_renewal_pending' => 'হোস্টিং নবায়নের অপেক্ষায়',
        'suspended' => 'স্থগিত',
        'maintenance' => 'রক্ষণাবেক্ষণ চলছে',
        'closed' => 'বন্ধ',
    ],

    'supplier' => [
        'draft' => 'খসড়া',
        'verification_pending' => 'যোগাযোগ যাচাইয়ের অপেক্ষায়',
        'kyc_pending' => 'কেওয়াইসি অপেক্ষমাণ',
        'under_review' => 'পর্যালোচনাধীন',
        'correction_required' => 'পুনরায় জমা প্রয়োজন',
        'awaiting_approval' => 'অনুমোদনের অপেক্ষায়',
        'approved' => 'সক্রিয়',
        'rejected' => 'প্রত্যাখ্যাত',
        'suspended' => 'স্থগিত',
        'closed' => 'বন্ধ',
    ],

    'listing' => [
        'draft' => 'খসড়া',
        'submitted' => 'জমা দেওয়া হয়েছে',
        'under_review' => 'পর্যালোচনাধীন',
        'correction_required' => 'সংশোধন প্রয়োজন',
        'approved' => 'অনুমোদিত',
        'partially_approved' => 'আংশিক অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'suspended' => 'স্থগিত',
        'archived' => 'আর্কাইভ করা হয়েছে',
    ],

    'withdrawal' => [
        'requested' => 'অনুরোধ করা হয়েছে',
        'under_review' => 'পর্যালোচনাধীন',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'processing' => 'প্রক্রিয়াধীন',
        'paid' => 'পরিশোধিত',
        'failed' => 'ব্যর্থ',
        'reversed' => 'বিপরীত করা হয়েছে',
    ],

    'return' => [
        'requested' => 'অনুরোধ করা হয়েছে',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'received' => 'গ্রহণ করা হয়েছে',
        'refunded' => 'অর্থ ফেরত দেওয়া হয়েছে',
        'cancelled' => 'বাতিল',
        'waiting_for_parcel' => 'গ্রহণের অপেক্ষায়',
        'parcel_received' => 'গ্রহণ করা হয়েছে',
        'under_inspection' => 'যাচাই চলছে',
        'inspection_approved' => 'যাচাই অনুমোদিত',
        'inspection_rejected' => 'যাচাই প্রত্যাখ্যাত',
        'settlement_pending' => 'রিফান্ড বা সমন্বয় অপেক্ষমাণ',
        'completed' => 'সম্পন্ন',
    ],

    'payable' => [
        'pending' => 'অপেক্ষমাণ',
        'eligible' => 'যোগ্য',
        'settled' => 'নিষ্পত্তিকৃত',
        'partially_reversed' => 'আংশিক বিপরীত করা হয়েছে',
        'reversed' => 'বিপরীত করা হয়েছে',
        'cancelled' => 'বাতিল',
        'on_hold' => 'স্থগিত রাখা হয়েছে',
    ],

    'supplier_kyc' => [
        'draft' => 'খসড়া',
        'submitted' => 'জমা দেওয়া হয়েছে',
        'under_review' => 'পর্যালোচনাধীন',
        'correction_required' => 'সংশোধন প্রয়োজন',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
    ],

    'storefront_profit' => [
        'awaiting_facts' => 'অপেক্ষমাণ',
        'holding' => '২৪ ঘণ্টার জন্য রাখা হয়েছে',
        'blocked' => 'স্থগিত',
        'review_required' => 'পর্যালোচনা প্রয়োজন',
        'released' => 'জমা হয়েছে',
        'reversed' => 'ফেরত নেওয়া হয়েছে',
        'no_profit' => 'মুনাফা নেই',
        'reported_only' => 'শুধু রিপোর্ট',
        'failed' => 'জমা ব্যর্থ',
        'cancelled' => 'বাতিল',
    ],

    'commission' => [
        'skipped' => 'পরিশোধ হয়নি',
        'pending' => 'অপেক্ষমাণ',
        'paid' => 'পরিশোধিত',
        'cancelled' => 'বাতিল',
        'reversed' => 'বিপরীত করা হয়েছে',
        'reversal_owed' => 'বিপরীতকরণ বাকি',
    ],

    'kyc' => [
        'draft' => 'খসড়া',
        'submitted' => 'জমা দেওয়া হয়েছে',
        'under_review' => 'পর্যালোচনাধীন',
        'resubmission_required' => 'পুনরায় জমা প্রয়োজন',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
    ],

    'kyc_purpose' => [
        'onboarding' => 'নিবন্ধন',
        'correction' => 'সংশোধন',
        'reverification' => 'পুনঃযাচাই',
    ],

    'kyc_consequence' => [
        'warning_only' => 'শুধু জানানো হবে',
        'block_new_orders' => 'নতুন অর্ডার নেওয়া যাবে না',
        'block_publishing' => 'নতুন পণ্য প্রকাশ করা যাবে না',
        'block_withdrawals' => 'নতুন উত্তোলন করা যাবে না',
        'suspend_after_deadline' => 'সময়সীমা পেরোলে অ্যাকাউন্ট স্থগিত',
    ],

    'offer' => [
        'active' => 'সক্রিয়',
        'suspended' => 'স্থগিত',
    ],

    'allocation_source' => [
        'warehouse' => 'কেন্দ্রীয় গুদাম',
        'supplier_offer' => 'ভেন্ডর',
    ],

    'allocation' => [
        'active' => 'সক্রিয়',
        'released' => 'অবমুক্ত',
        'superseded' => 'প্রতিস্থাপিত',
        'cancelled' => 'বাতিল',
    ],

    // অর্ডার সংশোধন (D38)।
    'order_revision' => [
        'applied' => 'প্রয়োগ করা হয়েছে',
    ],

    'wholesale_change' => [
        'saved' => 'রাখা হয়েছে',
        'awaiting_payment' => 'পেমেন্টের অপেক্ষায়',
        'applied' => 'করা হয়েছে',
        'cancelled' => 'বাতিল',
        'expired' => 'সময় শেষ',
        'refunded' => 'টাকা ফেরত',
    ],

    'revision_payment' => [
        'none' => 'পরিমাণে কোনো পরিবর্তন নেই',
        'payment_amount_updated' => 'পেমেন্টের পরিমাণ হালনাগাদ হয়েছে',
        'cod_amount_updated' => 'ক্যাশ অন ডেলিভারির পরিমাণ হালনাগাদ হয়েছে',
        'balance_due' => 'গ্রাহকের কাছে বাকি পাওনা',
        'refund_due' => 'গ্রাহককে রিফান্ড দিতে হবে',
        'wallet_charged' => 'ওয়ালেট থেকে নেওয়া হয়েছে',
        'wallet_refunded' => 'ওয়ালেটে ফেরত দেওয়া হয়েছে',
        'paid_online' => 'অনলাইনে পরিশোধিত',
    ],

    'revision_courier' => [
        'none' => 'কুরিয়ারে প্রভাব নেই',
        'not_booked' => 'এখনো কোনো কুরিয়ার বুক করা হয়নি',
        'recorded_not_sent' => 'শুধু নথিভুক্ত; কুরিয়ারকে হালনাগাদ করা হয়নি',
    ],

    'revision_line' => [
        'added' => 'যোগ করা হয়েছে',
        'removed' => 'সরানো হয়েছে',
        'quantity_changed' => 'পরিমাণ পরিবর্তিত',
        'variant_changed' => 'ভ্যারিয়েশন পরিবর্তিত',
        'price_changed' => 'মূল্য পরিবর্তিত',
    ],

    'revision_adjustment' => [
        'payment_amount_updated' => 'পেমেন্টের পরিমাণ পুনরায় নথিভুক্ত',
        'balance_due_payment' => 'বাকি পাওনার পেমেন্ট খোলা হয়েছে',
        'refund_request' => 'রিফান্ডের অনুরোধ করা হয়েছে',
        'wallet_debit' => 'ওয়ালেট থেকে কাটা হয়েছে',
        'wallet_credit' => 'ওয়ালেটে জমা হয়েছে',
        'stock_released' => 'স্টক অবমুক্ত হয়েছে',
        'stock_reserved' => 'স্টক সংরক্ষিত হয়েছে',
        'stock_returned_from_processing' => 'প্রসেসিং থেকে স্টক ফেরত',
        'allocation_stood_down' => 'উৎস বরাদ্দ প্রত্যাহার',
        'supplier_payable_cancelled' => 'ভেন্ডরের পাওনা বাতিল',
        'supplier_payable_accrued' => 'ভেন্ডরের পাওনা নথিভুক্ত',
        'invoice_adjustment' => 'ইনভয়েস সমন্বয় জারি হয়েছে',
        'courier_follow_up' => 'কুরিয়ারের বিষয়ে পদক্ষেপ দরকার',
    ],

    'user' => [
        'active' => 'সক্রিয়',
        'locked' => 'লক করা হয়েছে',
        'suspended' => 'স্থগিত',
        'closed' => 'বন্ধ',
    ],

    'product' => [
        'draft' => 'খসড়া',
        'pending_review' => 'পর্যালোচনার অপেক্ষায়',
        'active' => 'সক্রিয়',
        'inactive' => 'নিষ্ক্রিয়',
        'out_of_stock' => 'মজুত নেই',
        'discontinued' => 'বন্ধ করা হয়েছে',
        'archived' => 'আর্কাইভ করা হয়েছে',
        'partner_selling_enabled' => 'পার্টনার সেলিং চালু',
        'partner_selling_disabled' => 'পার্টনার সেলিং বন্ধ',
        'wholesale_enabled' => 'পাইকারি চালু',
        'wholesale_disabled' => 'পাইকারি বন্ধ',
    ],

    'stock_reservation' => [
        'active' => 'সক্রিয়',
        'committed' => 'নিশ্চিত করা হয়েছে',
        'released' => 'ছেড়ে দেওয়া হয়েছে',
        'expired' => 'মেয়াদ শেষ',
    ],

    'partner_gateway_support' => [
        'supported_tested' => 'সমর্থিত ও পরীক্ষিত',
        'implemented_unverified' => 'তৈরি আছে, এখনও যাচাই হয়নি',
        'unsupported' => 'পার্টনার গেটওয়ের জন্য সমর্থিত নয়',
    ],

    'receivable_collection' => [
        'pending_collection' => 'ওয়ালেট থেকে আদায়ের অপেক্ষায়',
        'wallet_insufficient' => 'ওয়ালেটে যথেষ্ট টাকা নেই',
        'reservation_recovery_required' => 'স্টক পুনরুদ্ধার প্রয়োজন',
        'collected' => 'আদায় হয়েছে',
        'deadline_expired_refund_required' => 'সময় শেষ, ফেরত প্রয়োজন',
        'partially_reversed' => 'আংশিক বাতিল',
        'reversed' => 'বাতিল',
    ],

    'wallet_transaction' => [
        'initiated' => 'শুরু করা হয়েছে',
        'pending' => 'অপেক্ষমাণ',
        'on_hold' => 'স্থগিত রাখা হয়েছে',
        'under_review' => 'পর্যালোচনাধীন',
        'approved' => 'অনুমোদিত',
        'available' => 'ব্যবহারযোগ্য',
        'settled' => 'নিষ্পত্তিকৃত',
        'paid' => 'পরিশোধিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'failed' => 'ব্যর্থ',
        'cancelled' => 'বাতিল',
        'reversed' => 'বিপরীত করা হয়েছে',
    ],

    'package_offer' => [
        'scheduled' => 'নির্ধারিত',
        'active' => 'সক্রিয়',
        'expired' => 'মেয়াদ শেষ',
        'disabled' => 'বন্ধ',
    ],

    'user_package' => [
        'pending_payment' => 'পেমেন্টের অপেক্ষায়',
        'active' => 'সক্রিয়',
        'renewal_due' => 'নবায়ন বাকি',
        'grace_period' => 'অতিরিক্ত সময়সীমা',
        'expired' => 'মেয়াদ শেষ',
        'cancelled' => 'বাতিল',
        'superseded' => 'প্রতিস্থাপিত',
    ],

    'refund' => [
        'requested' => 'সিদ্ধান্তের অপেক্ষায়',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'processed' => 'অর্থ ফেরত দেওয়া হয়েছে',
        'failed' => 'অর্থ ফেরত ব্যর্থ',
    ],

    'domain_routing' => [
        'unverified' => 'যাচাই হয়নি',
        'verified' => 'যাচাইকৃত',
        'active' => 'স্টোরফ্রন্টে চালু',
        'suspended' => 'স্থগিত',
    ],

    'courier_return' => [
        'waiting_for_parcel' => 'গ্রহণের অপেক্ষায়',
        'received' => 'গ্রহণ করা হয়েছে',
        'cancelled' => 'ফেরত আসছে না',
    ],

    'damage' => [
        'reported' => 'জানানো হয়েছে',
        'awaiting_receipt' => 'গ্রহণের অপেক্ষায়',
        'received' => 'গ্রহণ করা হয়েছে',
        'under_inspection' => 'যাচাই চলছে',
        'liability_review' => 'দায় পর্যালোচনা',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'financial_posting_pending' => 'হিসাবে তোলার অপেক্ষায়',
        'finalized' => 'চূড়ান্ত',
        'dispatch_requested' => 'ডেলিভারির অনুরোধ করা হয়েছে',
        'dispatched' => 'পাঠানো হয়েছে',
        'received_by_partner' => 'পার্টনার বুঝে পেয়েছেন',
    ],

    'damage_source' => [
        'return_inspection' => 'ফেরত আসা পণ্যে পাওয়া গেছে',
        'delivered_report' => 'ডেলিভারি হওয়া পণ্যে জানানো হয়েছে',
    ],

    'damage_condition' => [
        'broken' => 'ভাঙা',
        'torn' => 'ছেঁড়া',
        'stained' => 'দাগ লাগা',
        'defective' => 'ত্রুটিপূর্ণ',
        'missing_parts' => 'অংশ নেই',
        'water_damaged' => 'পানিতে নষ্ট',
        'crushed' => 'চাপা পড়া',
        'other' => 'অন্যান্য',
    ],

    'damage_cause' => [
        'packing' => 'প্যাকিং',
        'warehouse_handling' => 'গুদামে হ্যান্ডলিং',
        'courier_transit' => 'কুরিয়ারে পরিবহন',
        'partner_handling' => 'পার্টনারের হ্যান্ডলিং',
        'customer_misuse' => 'ক্রেতার অব্যবহার',
        'manufacturing_defect' => 'উৎপাদনজনিত ত্রুটি',
        'unknown' => 'অজানা',
    ],

    'damage_valuation' => [
        'suggested_price' => 'বিক্রির সময়ের প্রস্তাবিত বিক্রয়মূল্য',
        'platform_retained' => 'বিক্রির সময়ের প্ল্যাটফর্মের অংশ',
        'none' => 'কোনো মূল্য নথিভুক্ত নেই',
    ],

    'damage_dispatch' => [
        'requested' => 'অনুরোধ করা হয়েছে',
        'dispatched' => 'পাঠানো হয়েছে',
        'received_by_partner' => 'পাওয়া গেছে',
    ],

    'case_evidence_purpose' => [
        'request' => 'অনুরোধের সঙ্গে',
        'receipt' => 'গ্রহণের সময়',
        'inspection' => 'যাচাইয়ের সময়',
        'responsibility_review' => 'দায় পর্যালোচনার সময়',
    ],

    'return_case_type' => [
        'return' => 'ফেরত',
        'exchange' => 'বদল',
    ],

    'return_charge_kind' => [
        'return_charge' => 'ফেরত চার্জ',
        'exchange_delivery' => 'বদলের ডেলিভারি',
        'damage_loss' => 'ক্ষতির খরচ',
        'damage_delivery' => 'ক্ষতিগ্রস্ত পণ্যের ডেলিভারি',
        'exchange_share' => 'বদলের দামের পার্থক্য',
    ],

    'delivery_outcome' => [
        'shipped' => 'পাঠানো হয়েছে',
        'in_transit' => 'পথে আছে',
        'out_for_delivery' => 'ডেলিভারির জন্য বের হয়েছে',
        'delivered' => 'ডেলিভার্ড',
        'partially_delivered' => 'আংশিক ডেলিভার্ড',
        'delivery_charge_collected' => 'ডেলিভারি চার্জ সংগৃহীত',
        'return_in_progress' => 'ফেরত চলছে',
        'returned' => 'ফেরত এসেছে',
        'cancelled' => 'বাতিল',
        'failed_delivery' => 'ডেলিভারি ব্যর্থ',
    ],

    'product_acceptance' => [
        'accepted' => 'গ্রহণ করেছেন',
        'refused' => 'প্রত্যাখ্যান করেছেন',
        'partial' => 'আংশিক গ্রহণ',
    ],

    'return_progress' => [
        'not_applicable' => 'প্রযোজ্য নয়',
        'pending' => 'অপেক্ষমাণ',
        'confirmed' => 'নিশ্চিত',
    ],

    'charge_responsibility' => [
        'partner' => 'পার্টনার',
        'banij' => 'বণিজ',
        'customer' => 'গ্রাহক',
        'courier' => 'কুরিয়ার',
        'shared' => 'কাস্টম / ভাগাভাগি',
    ],

    'partner_payable' => [
        'pending' => 'বকেয়া',
        'partially_paid' => 'আংশিক পরিশোধিত',
        'paid' => 'পরিশোধিত',
        'reversed' => 'রিভার্স হয়েছে',
        'cancelled' => 'বাতিল',
    ],

    'charge_party' => [
        'partner' => 'পার্টনার',
        'banij' => 'বণিজ',
        'customer' => 'গ্রাহক',
        'courier' => 'কুরিয়ার',
    ],

    'delivery_charge_kind' => [
        'delivery_shortfall' => 'অপরিশোধিত ডেলিভারি চার্জ',
        'return_charge' => 'রিটার্ন চার্জ',
        'cod_shortfall' => 'COD ঘাটতি',
        'redelivery' => 'পুনরায় ডেলিভারি',
        'return_damage' => 'ক্ষতিগ্রস্ত ফেরত',
    ],

    'undelivered_refund_status' => [
        'requested' => 'অনুরোধ করা হয়েছে',
        'completed' => 'ফেরত দেওয়া হয়েছে',
        'rejected' => 'প্রত্যাখ্যাত',
        'failed' => 'গেটওয়েতে ব্যর্থ',
    ],
    'delivery_charge_status' => [
        'recorded' => 'লিপিবদ্ধ (বণিজ)',
        'posted' => 'কর্তন করা হয়েছে',
        'outstanding' => 'কর্তন বাকি',
        'settled' => 'পরে কর্তন করা হয়েছে',
        'recoverable' => 'আদায়যোগ্য',
        'recovered' => 'আদায় হয়েছে',
        'reversed' => 'বাতিলকৃত',
    ],

    'return_charge_status' => [
        'recorded' => 'নথিভুক্ত (বণিজ)',
        'posted' => 'পোস্ট করা হয়েছে',
        'outstanding' => 'বকেয়া',
        'settled' => 'নিষ্পত্তি হয়েছে',
        'reversed' => 'বিপরীত করা হয়েছে',
    ],

    'return_disposition' => [
        'restock' => 'আবার বিক্রির জন্য',
        'damaged' => 'ক্ষতিগ্রস্ত',
        'quarantine' => 'যাচাইয়ের জন্য আলাদা রাখা',
    ],

    'learning_audience' => [

        'partners' => 'পার্টনার',

        'vendors' => 'ভেন্ডর',

        'everyone' => 'পার্টনার ও ভেন্ডর',

    ],

    'learning_video' => [

        'draft' => 'খসড়া',

        'scheduled' => 'নির্ধারিত',

        'published' => 'প্রকাশিত',

        'unpublished' => 'অপ্রকাশিত',

        'archived' => 'আর্কাইভ করা',

    ],

    'learning_source' => [

        'youtube' => 'ইউটিউব',

        'vimeo' => 'ভিমিও',

        'bunny' => 'বানি স্ট্রিম',

        'cloudflare_stream' => 'ক্লাউডফ্লেয়ার স্ট্রিম',

        'r2' => 'ক্লাউডফ্লেয়ার R2',

        'url' => 'বাইরের ভিডিও লিংক (MP4 বা HLS)',

    ],

    'return_initiator' => [
        'partner' => 'পার্টনার',
        'staff' => 'কর্মী',
        'customer' => 'ক্রেতা (স্টোরফ্রন্ট)',
    ],

    'exchange_payment_method' => [
        'cod' => 'ক্যাশ অন ডেলিভারি',
        'online' => 'অনলাইন',
    ],

    'exchange_delivery_bearer' => [
        'customer' => 'গ্রাহক',
        'partner' => 'পার্টনার',
        'banij' => 'বণিজ',
    ],

    'return_party' => [
        'partner' => 'পার্টনার',
        'banij' => 'বণিজ',
    ],

    'return_reason' => [
        'damaged' => 'ক্ষতিগ্রস্ত অবস্থায় পৌঁছেছে',
        'wrong_item' => 'ভুল পণ্য পাঠানো হয়েছে',
        'not_as_described' => 'বর্ণনার সঙ্গে মেলে না',
        'missing_parts' => 'অংশ নেই',
        'changed_mind' => 'ক্রেতা মত বদলেছেন',
        'other' => 'অন্য কারণ',
    ],

    'return_refund_state' => [
        'not_required' => 'রিফান্ড নেই',
        'pending' => 'রিফান্ড অপেক্ষমাণ',
        'completed' => 'রিফান্ড হয়েছে',
        'failed' => 'রিফান্ড ব্যর্থ',
        'manual_review' => 'হাতে নিষ্পত্তি দরকার',
    ],
    'support_ticket' => [
        'open' => 'খোলা',
        'in_progress' => 'কাজ চলছে',
        'awaiting_reply' => 'আপনার উত্তরের অপেক্ষায়',
        'resolved' => 'সমাধান হয়েছে',
        'closed' => 'বন্ধ',
    ],
    'support_priority' => [
        'low' => 'কম',
        'normal' => 'সাধারণ',
        'high' => 'বেশি',
        'urgent' => 'জরুরি',
    ],

    // একটি অ্যাকাউন্টে স্টাফ যে ফিচার সীমিত করতে পারেন (D137)।
    'restricted_feature' => [
        'wholesale_ordering' => 'হোলসেল অর্ডার',
        'partner_selling' => 'পার্টনার সেলিং',
        'website_management' => 'ওয়েবসাইট ব্যবস্থাপনা',
        'storefront_access' => 'স্টোরফ্রন্ট অ্যাক্সেস',
        'product_publishing' => 'পণ্য প্রকাশ',
        'product_management' => 'পণ্য ব্যবস্থাপনা',
        'manual_order_creation' => 'হাতে অর্ডার তৈরি',
        'order_modification' => 'অর্ডার পরিবর্তন',
        'my_products' => 'মাই প্রোডাক্টস',
        'wallet_withdrawal' => 'ওয়ালেট উত্তোলন',
        'content_library' => 'কনটেন্ট লাইব্রেরি',
        'coupon_management' => 'কুপন ব্যবস্থাপনা',
        'team_management' => 'টিম ব্যবস্থাপনা',
        'product_submission' => 'পণ্য জমা',
        'product_modification' => 'পণ্য পরিবর্তন',
        'price_modification' => 'দাম পরিবর্তন',
        'stock_management' => 'স্টক ব্যবস্থাপনা',
        'product_supply' => 'পণ্য সরবরাহ',
        'withdrawal_requests' => 'উত্তোলনের অনুরোধ',
        'order_placement' => 'অর্ডার দেওয়া',
        'cash_on_delivery' => 'ক্যাশ অন ডেলিভারি',
        'coupon_usage' => 'কুপন ব্যবহার',
    ],
    'supplier_fulfilment_commitment' => [
        'awaiting_confirmation' => 'গ্রহণের অপেক্ষায়',
        'confirmed' => 'গৃহীত',
        'preparing' => 'প্রস্তুত হচ্ছে',
        'ready' => 'সংগ্রহের জন্য প্রস্তুত',
        'handed_over' => 'হস্তান্তরিত',
        'under_verification' => 'যাচাই চলছে',
        'approved' => 'অনুমোদিত',
        'rejected' => 'প্রত্যাখ্যাত',
        'completed' => 'সম্পন্ন',
        'failed' => 'ব্যর্থ',
        'cancelled' => 'বাতিল',
    ],
];
