<?php

return [
    'assigned' => ':name now holds this Product.',
    'no_margin_warning' => 'Note: the base price is above the Product\'s wholesale price, so it leaves no margin.',
    'price_changed' => 'The Vendor Base Price was updated.',
    'assigned_by' => 'Assigned by :name on :date',
    'listed' => 'From the Vendor\'s approved listing',
    'updated' => 'Updated :date',

    'errors' => [
        'product_not_found' => 'That Product could not be found.',
        'supplier_not_found' => 'That Vendor could not be found.',
        'variant_not_found' => 'That variation could not be found.',
    ],

    'fields' => [
        'supplier' => 'Vendor',
        'variant' => 'Variation',
        'base_price' => 'Vendor Base Price',
        'supply_mode' => 'Supply mode',
        'quantity' => 'Available quantity',
        'capacity_label' => 'Fulfilment capacity (optional)',
        'capacity' => 'Capacity :count',
        'availability' => 'Stock / capacity',
        'lead_time' => 'Lead time (days)',
        'days' => ':count day(s)',
        'reason' => 'Reason (optional)',
        'reason_required' => 'Reason (required)',
    ],

    'modes' => [
        'ready_stock' => 'Ready stock',
        'on_demand' => 'On demand',
        'pre_order' => 'Pre-order',
    ],

    'section' => [
        'title' => 'Vendors',
        'description' => 'The Vendors that hold this Product and what each is paid per unit. Prices, stock and approval are the Vendor offer\'s own; the Product\'s platform prices are not changed here.',
        'assign' => 'Assign to Vendor',
        'none' => 'No Vendor holds this Product yet.',
        'view' => 'View vendor',
        'view_product' => 'View product',
        'edit_price' => 'Edit price',
        'suspend' => 'Suspend',
        'reactivate' => 'Reactivate',
    ],

    'assign_dialog' => [
        'title' => 'Assign to Vendor',
        'description' => 'Choose an approved Vendor and the price payable to them for one unit. This becomes the Vendor\'s offer on this Product.',
        'none' => 'No Vendor chosen',
        'choose' => 'Choose vendor',
        'use_supplier' => 'Use this vendor',
        'pick_variant' => 'Choose a variation',
        'price_help' => 'Payable to the Vendor per unit, in Taka. A price above the Product\'s wholesale price is allowed, with a margin warning.',
        'confirm' => 'Assign',
    ],

    'price_dialog' => [
        'title' => 'Change Vendor Base Price',
        'description' => 'A new price version is recorded. Allocations and payables already made keep the price they were made at.',
        'confirm' => 'Save price',
    ],

    'status_dialog' => [
        'suspend_title' => 'Suspend this offer',
        'suspend_description' => 'The Vendor cannot be chosen for new allocations until it is reactivated.',
        'reactivate_title' => 'Reactivate this offer',
        'reactivate_description' => 'The Vendor can be chosen for allocations again.',
    ],

    'picker' => [
        'title' => 'Choose a vendor',
        'description' => 'Approved Vendors. Search by name, reference, email or mobile.',
        'search' => 'Search vendors',
        'none' => 'No Vendor matches.',
        'failed' => 'Vendors could not be loaded.',
        'select' => 'Select',
        'selected' => 'Selected',
        'done' => 'Done',
        'load_more' => 'Load more',
        'count' => '{0} None selected|{1} 1 selected|[2,*] :count selected',
    ],

    'supplier_section' => [
        'title' => 'Products',
        'description' => 'The Products this Vendor holds, from approved listings and from assignment.',
        'none' => 'This Vendor holds no Product yet.',
    ],
];
