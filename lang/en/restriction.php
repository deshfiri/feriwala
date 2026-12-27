<?php

/*
 * Feature restrictions (D137): staff stopping single features of a partner or
 * vendor without suspending it, and what the account sees meanwhile.
 */
return [
    // What each stops, for the staff panel. Names are in status.restricted_feature.
    'features' => [
        'wholesale_ordering' => 'No new wholesale cart, checkout or orders. Earlier wholesale orders stay open to view and pay.',
        'partner_selling' => 'No new Partner Selling products added to their websites. Products already there keep selling.',
        'website_management' => 'No changes to website settings, design, marketing or integration. The website stays online.',
        'storefront_access' => 'Their website stays open to browse but takes no new orders. Orders already placed carry on.',
        'product_publishing' => 'No products published to their websites. Published products stay up.',
        'product_management' => 'No website products added, changed or removed.',
        'manual_order_creation' => 'No orders placed by hand for their customers.',
        'order_modification' => 'No order details, items changed or cancelled by them. Orders still move on as usual.',
        'my_products' => 'No products sent from My Products or put on their websites from there.',
        'wallet_withdrawal' => 'No new withdrawal requests. Balance, payments in and statements stay as they are.',
        'content_library' => 'The Content Library is closed to them.',
        'coupon_management' => 'No website coupons added, changed, switched or deleted. Existing coupons keep working.',
        'team_management' => 'No staff invited, re-roled or removed.',
        'product_submission' => 'No new product listings or lots sent for review.',
        'product_modification' => 'No listings or lots changed, archived or given new pictures.',
        'price_modification' => 'No changes to their prices.',
        'stock_management' => 'No stock or availability changes.',
        'product_supply' => 'Not chosen to supply new orders. Orders already assigned carry on.',
        'withdrawal_requests' => 'No new withdrawal requests. Balance and payments stay as they are.',
        'order_placement' => 'No new orders on any Banij website, online or placed by the shop. Orders already placed carry on.',
        'cash_on_delivery' => 'No cash on delivery on any Banij website. Paying online still works.',
        'coupon_usage' => 'No coupons on any Banij website. Orders at full price still work.',
    ],

    // Why a vendor is passed over when Banij chooses who supplies an order.
    'supply_restricted' => 'Staff have restricted this Vendor from supplying new orders.',

    'lengths' => [
        '24_hours' => '24 hours',
        '3_days' => '3 days',
        '7_days' => '7 days',
        '15_days' => '15 days',
        '30_days' => '30 days',
        'custom' => 'Custom date and time',
        'until_removed' => 'Until removed',
    ],

    // What the account sees in a restricted section, and in the error pop-up.
    'locked' => [
        'title' => 'Access Restricted',
        'description' => 'Your access to this feature is currently restricted. Please open a support ticket for help.',
        'until' => 'Restricted until :date.',
        'contact' => 'Contact Support',
        'summary_title' => 'Some features of your account are restricted',
        'summary_item_until' => ':feature, until :date',
    ],

    // Lines inside a notification, put together when it is read.
    'notice' => [
        'item' => ':feature (:until)',
        'until' => 'until :date',
        'until_removed' => 'until removed',
        'separator' => ', ',
    ],

    'mail' => [
        'help' => 'Everything else in your account works as usual. If you have a question, open a support ticket.',
        'contact' => 'Contact Support',
    ],

    // The staff panel.
    'panel' => [
        'action' => 'Restrictions',
        'title' => 'Restrictions',
        'description' => 'Stop single features without suspending the account. Everything already under way carries on.',
        'pill' => 'Restricted · :count',
        'in_force' => 'In force',
        'none' => 'No restrictions in force.',
        'history' => 'History',
        'no_history' => 'No restriction has been applied yet.',
        'add' => 'Add restriction',
        'add_title' => 'Add restrictions',
        'add_description' => 'Choose the features to stop, and how long each lasts.',
        'apply' => 'Apply restrictions',
        'apply_count' => '{1} Apply 1 restriction|[2,*] Apply :count restrictions',
        'choose' => 'Features',
        'length' => 'How long',
        'ends_at' => 'Ends',
        'reason' => 'Reason',
        'reason_help' => 'Staff only. The account is never shown it.',
        'change_reason' => 'Reason for the change',
        'remove_reason' => 'Reason for removing',
        'started' => 'Started',
        'ends_now' => 'Ends now',
        'applied_by' => 'Applied by',
        'edit' => 'Edit',
        'edit_title' => 'Change :feature',
        'edit_description' => 'Choose a new end. It counts from now.',
        'save' => 'Save changes',
        'remove' => 'Remove',
        'remove_selected' => 'Remove selected (:count)',
        'close' => 'Close',
        'remove_title' => '{1} Remove 1 restriction|[2,*] Remove :count restrictions',
        'remove_description' => 'The account gets these features back at once. Other restrictions stay.',
        'remove_confirm' => 'Remove',
        'select' => 'Select :feature',
        'until' => 'Until :date',
        'until_removed' => 'Until removed',
        'sensitive' => 'Password needed',
        'already' => 'Already restricted',
        'cancel' => 'Cancel',
        'not_restrictable' => 'Restrictions can be applied once the account is active.',
    ],

    'history' => [
        'events' => [
            'applied' => 'Restricted',
            'extended' => 'Extended',
            'changed' => 'End changed',
            'removed' => 'Removed',
            'expired' => 'Ran out',
        ],
        'by_system' => 'Automatically',
    ],

    'refused' => [
        'not_restrictable' => 'This account cannot be restricted now: it is not active yet, or it is closed.',
        'not_offered' => ':feature cannot be restricted for this account.',
        'already' => ':feature is already restricted. Change that restriction instead.',
        'end_in_past' => 'Choose an end after now.',
        'end_missing' => 'Choose when it ends.',
        'not_in_force' => 'That restriction has already ended.',
    ],

    'flash' => [
        'applied' => '{1} Restriction applied.|[2,*] :count restrictions applied.',
        'changed' => 'Restriction changed.',
        'removed' => '{1} Restriction removed.|[2,*] :count restrictions removed.',
    ],
    // A customer's number restricted Banij-wide (D137, Release 3).
    'customer' => [
        'action' => 'Restrict customer',
        'notice_title' => 'Banij has restricted this customer on every website',
        'description' => 'Stop orders, cash on delivery or coupons for this mobile number on every Banij website. Orders already placed carry on.',
        'remove_description' => 'The customer can use these again at once. Other restrictions stay.',
        'reason_help' => 'Staff only. The customer and the shop are never shown it.',
    ],
];
