<?php

/*
 * Every status label shown to a reader, keyed exactly the way
 * App\Support\Status\HasTranslatedLabel looks them up: status.<group>.<value>.
 *
 * <value> is each enum's own ->value — never translate the value itself,
 * only what is read here. A status introduced without a line here still
 * displays (the trait falls back to a humanized version of the value), so
 * this file is a completeness aid, not a hard dependency.
 */

return [
    'delivery_area' => [
        'inside_dhaka' => 'Inside Dhaka',
        'sub_dhaka' => 'Sub-Dhaka',
        'outside_dhaka' => 'Outside Dhaka',
    ],
    'announcement' => [
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'sending' => 'Sending',
        'sent' => 'Sent',
        'archived' => 'Archived',
    ],
    'announcement_kind' => [
        'announcement' => 'Announcement',
        'notice' => 'Important notice',
        'general' => 'General notification',
    ],
    'account' => [
        'registered' => 'Registered',
        'mobile_verification_pending' => 'Mobile verification pending',
        'email_verification_pending' => 'Email verification pending',
        'kyc_pending' => 'KYC pending',
        'kyc_submitted' => 'KYC submitted',
        'kyc_under_review' => 'KYC under review',
        'kyc_resubmission_required' => 'KYC resubmission required',
        'kyc_approved' => 'KYC approved',
        'kyc_rejected' => 'KYC rejected',
        'package_selection_pending' => 'Package selection pending',
        'payment_pending' => 'Payment pending',
        'payment_verification_pending' => 'Payment verification pending',
        'approval_pending' => 'Pending verification',
        'active' => 'Active',
        'package_renewal_due' => 'Package renewal due',
        'package_expired' => 'Package expired',
        'low_wallet_balance' => 'Low wallet balance',
        'wallet_topup_required' => 'Add money to your wallet',
        'temporarily_restricted' => 'Temporarily restricted',
        'temporarily_disabled' => 'Temporarily disabled',
        'suspended' => 'Suspended',
        'closed' => 'Closed',
    ],

    'order' => [
        'stored' => 'Warehoused',
        'draft' => 'Draft',
        'new' => 'New',
        'pending_confirmation' => 'Pending confirmation',
        'customer_verification_pending' => 'Customer verification pending',
        'confirmed' => 'Confirmed',
        'payment_pending' => 'Payment pending',
        'paid' => 'Paid',
        'processing' => 'Processing',
        'stock_reserved' => 'Stock reserved',
        'ready_for_fulfillment' => 'Ready for fulfillment',
        'picking' => 'Picking',
        'packing' => 'Packing',
        'ready_for_pickup' => 'Ready for pickup',
        'courier_assigned' => 'Courier assigned',
        'shipped' => 'Shipped',
        'in_transit' => 'In transit',
        'delivered' => 'Delivered',
        'completed' => 'Completed',
        'delivery_failed' => 'Delivery failed',
        'on_hold' => 'On hold',
        'cancelled' => 'Cancelled',
        'return_requested' => 'Return requested',
        'return_approved' => 'Return approved',
        'returning' => 'Returning',
        'returned' => 'Returned',
        'refund_pending' => 'Refund pending',
        'partially_refunded' => 'Partially refunded',
        'refunded' => 'Refunded',
    ],

    'order_fulfillment' => [
        'pending_review' => 'Pending review',
        'source_allocation_pending' => 'Source allocation pending',
        'supplier_confirmation_pending' => 'Vendor confirmation pending',
        'processing' => 'Processing',
        'picking' => 'Picking',
        'packing' => 'Packing',
        'ready_for_dispatch' => 'Ready for dispatch',
        'partially_fulfilled' => 'Partially fulfilled',
        'fulfilled' => 'Fulfilled',
        'on_hold' => 'On hold',
        'cancelled' => 'Cancelled',
    ],

    // The one status everybody sees for an order (D50).
    'order_stage' => [
        'stored' => 'Warehoused',
        'pending' => 'Pending',
        'confirmed' => 'Confirmed',
        'processing' => 'Processing',
        'packed' => 'Packed',
        'shipped' => 'Shipped',
        'out_for_delivery' => 'Out for delivery',
        'delivered' => 'Delivered',
        'on_hold' => 'On hold',
        'cancelled' => 'Cancelled',
        'delivery_failed' => 'Delivery failed',
        'partially_delivered' => 'Partially delivered',
        'returned' => 'Returned',
        'exchange_requested' => 'Exchange requested',
        'exchanged' => 'Exchanged',
    ],
    'order_delivery' => [
        'not_shipped' => 'Not shipped',
        'courier_assigned' => 'Courier assigned',
        'shipped' => 'Shipped',
        'in_transit' => 'In transit',
        'out_for_delivery' => 'Out for delivery',
        'delivered' => 'Delivered',
        'failed_delivery' => 'Failed delivery',
        'return_requested' => 'Return requested',
        'returned' => 'Returned',
        'refunded' => 'Refunded',
        'on_hold' => 'On hold',
        'cancelled' => 'Cancelled',
        'partially_delivered' => 'Partially delivered',
    ],

    'order_courier' => [
        'unassigned' => 'No courier assigned',
        'assigned' => 'Courier assigned',
        'pickup_requested' => 'Pickup requested',
        'picked_up' => 'Picked up',
        'in_transit' => 'In transit',
        'delivered' => 'Delivered',
        'failed_delivery' => 'Failed delivery',
        'returned_to_origin' => 'Returned to origin',
        'cancelled' => 'Cancelled',
        'out_for_delivery' => 'Out for delivery',
        'partially_delivered' => 'Partially delivered',
    ],

    'payment' => [
        'draft' => 'Draft',
        'initiated' => 'Initiated',
        'pending' => 'Pending',
        'paid' => 'Paid',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        'refunded' => 'Refunded',
        'partially_refunded' => 'Partially refunded',
        'reconciliation_required' => 'Needs reconciliation',
    ],

    'website' => [
        'setup_pending' => 'Setup pending',
        'deposit_pending' => 'Deposit pending',
        'development' => 'In development',
        'api_connection_pending' => 'API connection pending',
        'active' => 'Active',
        'low_wallet_balance' => 'Low wallet balance',
        'grace_period' => 'Grace period',
        'temporarily_disabled' => 'Inactive',
        'package_expired' => 'Package expired',
        'domain_renewal_pending' => 'Domain renewal pending',
        'hosting_renewal_pending' => 'Hosting renewal pending',
        'suspended' => 'Suspended',
        'maintenance' => 'Maintenance',
        'closed' => 'Closed',
    ],

    'supplier' => [
        'draft' => 'Draft',
        'verification_pending' => 'Pending contact verification',
        'kyc_pending' => 'Pending KYC',
        'under_review' => 'Under review',
        'correction_required' => 'Resubmission required',
        'awaiting_approval' => 'Awaiting approval',
        'approved' => 'Active',
        'rejected' => 'Rejected',
        'suspended' => 'Suspended',
        'closed' => 'Closed',
    ],

    'listing' => [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'under_review' => 'Under review',
        'correction_required' => 'Correction required',
        'approved' => 'Approved',
        'partially_approved' => 'Partially approved',
        'rejected' => 'Rejected',
        'suspended' => 'Suspended',
        'archived' => 'Archived',
    ],

    'withdrawal' => [
        'requested' => 'Requested',
        'under_review' => 'Under review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'processing' => 'Processing',
        'paid' => 'Paid',
        'failed' => 'Failed',
        'reversed' => 'Reversed',
    ],

    'return' => [
        'requested' => 'Requested',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'received' => 'Received',
        'refunded' => 'Refunded',
        'cancelled' => 'Cancelled',
        'waiting_for_parcel' => 'Waiting to receive',
        'parcel_received' => 'Received',
        'under_inspection' => 'Under inspection',
        'inspection_approved' => 'Inspection approved',
        'inspection_rejected' => 'Inspection rejected',
        'settlement_pending' => 'Refund or adjustment pending',
        'completed' => 'Completed',
    ],

    'payable' => [
        'pending' => 'Pending',
        'eligible' => 'Eligible',
        'settled' => 'Settled',
        'partially_reversed' => 'Partially reversed',
        'reversed' => 'Reversed',
        'cancelled' => 'Cancelled',
        'on_hold' => 'On hold',
    ],

    'supplier_kyc' => [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'under_review' => 'Under review',
        'correction_required' => 'Correction required',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ],

    'storefront_profit' => [
        'awaiting_facts' => 'Pending',
        'holding' => 'Held for 24 hours',
        'blocked' => 'On hold',
        'review_required' => 'Needs review',
        'released' => 'Credited',
        'reversed' => 'Taken back',
        'no_profit' => 'No profit',
        'reported_only' => 'Reported only',
        'failed' => 'Credit failed',
        'cancelled' => 'Cancelled',
    ],

    'commission' => [
        'skipped' => 'Not paid',
        'pending' => 'Pending',
        'paid' => 'Paid',
        'cancelled' => 'Cancelled',
        'reversed' => 'Reversed',
        'reversal_owed' => 'Reversal owed',
    ],

    'kyc' => [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'under_review' => 'Under review',
        'resubmission_required' => 'Resubmission required',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ],

    'kyc_purpose' => [
        'onboarding' => 'Onboarding',
        'correction' => 'Correction',
        'reverification' => 'Re-verification',
    ],

    /*
     * What a re-verification costs the business while it is outstanding
     * (§7.4). Read by staff choosing them and by the account holder being
     * told what applies, so each one names the restriction rather than the
     * rule behind it.
     */
    'kyc_consequence' => [
        'warning_only' => 'Notify only',
        'block_new_orders' => 'No new orders',
        'block_publishing' => 'No new product publishing',
        'block_withdrawals' => 'No new withdrawals',
        'suspend_after_deadline' => 'Suspend after the deadline',
    ],

    'offer' => [
        'active' => 'Active',
        'suspended' => 'Suspended',
    ],

    'allocation_source' => [
        'warehouse' => 'Central Warehouse',
        'supplier_offer' => 'Vendor',
    ],

    'allocation' => [
        'active' => 'Active',
        'released' => 'Released',
        'superseded' => 'Replaced',
        'cancelled' => 'Cancelled',
    ],

    // Order revisions (D38).
    'order_revision' => [
        'applied' => 'Applied',
    ],

    'wholesale_change' => [
        'saved' => 'Saved',
        'awaiting_payment' => 'Waiting for payment',
        'applied' => 'Made',
        'cancelled' => 'Cancelled',
        'expired' => 'Ran out of time',
        'refunded' => 'Money returned',
    ],

    'revision_payment' => [
        'none' => 'No change to the amount',
        'payment_amount_updated' => 'Payment amount updated',
        'cod_amount_updated' => 'Cash-on-delivery amount updated',
        'balance_due' => 'Balance due from the customer',
        'refund_due' => 'Refund due to the customer',
        'wallet_charged' => 'Taken from the wallet',
        'wallet_refunded' => 'Returned to the wallet',
        'paid_online' => 'Paid online',
    ],

    'revision_courier' => [
        'none' => 'Courier not affected',
        'not_booked' => 'No courier booked yet',
        'recorded_not_sent' => 'Recorded only; the courier was not updated',
    ],

    'revision_line' => [
        'added' => 'Added',
        'removed' => 'Removed',
        'quantity_changed' => 'Quantity changed',
        'variant_changed' => 'Variation changed',
        'price_changed' => 'Price changed',
    ],

    'revision_adjustment' => [
        'payment_amount_updated' => 'Payment amount re-recorded',
        'balance_due_payment' => 'Balance-due payment opened',
        'refund_request' => 'Refund requested',
        'wallet_debit' => 'Wallet debited',
        'wallet_credit' => 'Wallet credited',
        'stock_released' => 'Stock released',
        'stock_reserved' => 'Stock reserved',
        'stock_returned_from_processing' => 'Stock returned from processing',
        'allocation_stood_down' => 'Source allocation stood down',
        'supplier_payable_cancelled' => 'Vendor payable cancelled',
        'supplier_payable_accrued' => 'Vendor payable recorded',
        'invoice_adjustment' => 'Invoice adjustment issued',
        'courier_follow_up' => 'Courier follow-up needed',
    ],

    'user' => [
        'active' => 'Active',
        'locked' => 'Locked',
        'suspended' => 'Suspended',
        'closed' => 'Closed',
    ],

    'product' => [
        'draft' => 'Draft',
        'pending_review' => 'Pending review',
        'active' => 'Active',
        'inactive' => 'Inactive',
        'out_of_stock' => 'Out of stock',
        'discontinued' => 'Discontinued',
        'archived' => 'Archived',
        'partner_selling_enabled' => 'Partner Selling enabled',
        'partner_selling_disabled' => 'Partner Selling disabled',
        'wholesale_enabled' => 'Wholesale enabled',
        'wholesale_disabled' => 'Wholesale disabled',
    ],

    'stock_reservation' => [
        'active' => 'Active',
        'committed' => 'Committed',
        'released' => 'Released',
        'expired' => 'Expired',
    ],

    'partner_gateway_support' => [
        'supported_tested' => 'Supported and tested',
        'implemented_unverified' => 'Implemented, not yet verified',
        'unsupported' => 'Not supported for Partner gateways',
    ],

    'receivable_collection' => [
        'pending_collection' => 'Awaiting Wallet collection',
        'wallet_insufficient' => 'Wallet insufficient',
        'reservation_recovery_required' => 'Stock recovery required',
        'collected' => 'Collected',
        'deadline_expired_refund_required' => 'Expired, refund required',
        'partially_reversed' => 'Partially reversed',
        'reversed' => 'Reversed',
    ],

    'wallet_transaction' => [
        'initiated' => 'Initiated',
        'pending' => 'Pending',
        'on_hold' => 'On hold',
        'under_review' => 'Under review',
        'approved' => 'Approved',
        'available' => 'Available',
        'settled' => 'Settled',
        'paid' => 'Paid',
        'rejected' => 'Rejected',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        'reversed' => 'Reversed',
    ],

    'package_offer' => [
        'scheduled' => 'Scheduled',
        'active' => 'Active',
        'expired' => 'Expired',
        'disabled' => 'Disabled',
    ],

    'user_package' => [
        'pending_payment' => 'Awaiting payment',
        'active' => 'Active',
        'renewal_due' => 'Renewal due',
        'grace_period' => 'Grace period',
        'expired' => 'Expired',
        'cancelled' => 'Cancelled',
        'superseded' => 'Replaced',
    ],

    'refund' => [
        'requested' => 'Awaiting decision',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'processed' => 'Refunded',
        'failed' => 'Refund failed',
    ],

    'domain_routing' => [
        'unverified' => 'Not verified',
        'verified' => 'Verified',
        'active' => 'On the storefront',
        'suspended' => 'Suspended',
    ],

    'courier_return' => [
        'waiting_for_parcel' => 'Waiting to receive',
        'received' => 'Received',
        'cancelled' => 'Not coming back',
    ],

    'damage' => [
        'reported' => 'Reported',
        'awaiting_receipt' => 'Waiting to receive',
        'received' => 'Received',
        'under_inspection' => 'Under inspection',
        'liability_review' => 'Liability review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'financial_posting_pending' => 'Waiting to be posted',
        'finalized' => 'Finalized',
        'dispatch_requested' => 'Delivery requested',
        'dispatched' => 'Dispatched',
        'received_by_partner' => 'Received by Partner',
    ],

    'damage_source' => [
        'return_inspection' => 'Found on a returned item',
        'delivered_report' => 'Reported on a delivered item',
    ],

    'damage_condition' => [
        'broken' => 'Broken',
        'torn' => 'Torn',
        'stained' => 'Stained',
        'defective' => 'Defective',
        'missing_parts' => 'Missing parts',
        'water_damaged' => 'Water damaged',
        'crushed' => 'Crushed',
        'other' => 'Other',
    ],

    'damage_cause' => [
        'packing' => 'Packing',
        'warehouse_handling' => 'Warehouse handling',
        'courier_transit' => 'Courier transit',
        'partner_handling' => 'Partner handling',
        'customer_misuse' => 'Customer misuse',
        'manufacturing_defect' => 'Manufacturing defect',
        'unknown' => 'Unknown',
    ],

    'damage_valuation' => [
        'suggested_price' => 'Suggested selling price when sold',
        'platform_retained' => 'Platform share when sold',
        'none' => 'No recorded value',
    ],

    'damage_dispatch' => [
        'requested' => 'Requested',
        'dispatched' => 'Dispatched',
        'received_by_partner' => 'Received',
    ],

    'case_evidence_purpose' => [
        'request' => 'With the request',
        'receipt' => 'At receipt',
        'inspection' => 'At inspection',
        'responsibility_review' => 'At responsibility review',
    ],

    'return_case_type' => [
        'return' => 'Return',
        'exchange' => 'Exchange',
    ],

    'return_charge_kind' => [
        'return_charge' => 'Return charge',
        'exchange_delivery' => 'Exchange delivery',
        'damage_loss' => 'Damage loss',
        'damage_delivery' => 'Damaged-item delivery',
        'exchange_share' => 'Exchange price difference',
    ],

    'delivery_outcome' => [
        'shipped' => 'Shipped',
        'in_transit' => 'In Transit',
        'out_for_delivery' => 'Out for Delivery',
        'delivered' => 'Delivered',
        'partially_delivered' => 'Partially Delivered',
        'delivery_charge_collected' => 'Delivery Charge Collected',
        'return_in_progress' => 'Return in Progress',
        'returned' => 'Returned',
        'cancelled' => 'Cancelled',
        'failed_delivery' => 'Failed Delivery',
    ],

    'product_acceptance' => [
        'accepted' => 'Accepted',
        'refused' => 'Refused',
        'partial' => 'Partly accepted',
    ],

    'return_progress' => [
        'not_applicable' => 'Not applicable',
        'pending' => 'Pending',
        'confirmed' => 'Confirmed',
    ],

    'charge_responsibility' => [
        'partner' => 'Partner',
        'banij' => 'Banij',
        'customer' => 'Customer',
        'courier' => 'Courier',
        'shared' => 'Custom / Shared',
    ],

    'partner_payable' => [
        'pending' => 'Pending',
        'partially_paid' => 'Partially paid',
        'paid' => 'Paid',
        'reversed' => 'Reversed',
        'cancelled' => 'Cancelled',
    ],

    'charge_party' => [
        'partner' => 'Partner',
        'banij' => 'Banij',
        'customer' => 'Customer',
        'courier' => 'Courier',
    ],

    'delivery_charge_kind' => [
        'delivery_shortfall' => 'Unpaid delivery charge',
        'return_charge' => 'Return charge',
        'cod_shortfall' => 'COD shortfall',
        'redelivery' => 'Resend delivery',
        'return_damage' => 'Damaged return',
    ],

    'undelivered_refund_status' => [
        'requested' => 'Requested',
        'completed' => 'Refunded',
        'rejected' => 'Rejected',
        'failed' => 'Failed at gateway',
    ],
    'delivery_charge_status' => [
        'recorded' => 'Recorded (Banij)',
        'posted' => 'Deducted',
        'outstanding' => 'Pending deduction',
        'settled' => 'Deducted later',
        'recoverable' => 'To recover',
        'recovered' => 'Recovered',
        'reversed' => 'Reversed',
    ],

    'return_charge_status' => [
        'recorded' => 'Recorded (Banij)',
        'posted' => 'Posted',
        'outstanding' => 'Outstanding',
        'settled' => 'Settled',
        'reversed' => 'Reversed',
    ],

    'return_disposition' => [
        'restock' => 'Back on sale',
        'damaged' => 'Damaged',
        'quarantine' => 'Held for inspection',
    ],

    'learning_audience' => [

        'partners' => 'Partners',

        'vendors' => 'Vendors',

        'everyone' => 'Partners and vendors',

    ],

    'learning_video' => [

        'draft' => 'Draft',

        'scheduled' => 'Scheduled',

        'published' => 'Published',

        'unpublished' => 'Unpublished',

        'archived' => 'Archived',

    ],

    'learning_source' => [

        'youtube' => 'YouTube',

        'vimeo' => 'Vimeo',

        'bunny' => 'Bunny Stream',

        'cloudflare_stream' => 'Cloudflare Stream',

        'r2' => 'Cloudflare R2',

        'url' => 'External video link (MP4 or HLS)',

    ],

    'return_initiator' => [
        'partner' => 'Partner',
        'staff' => 'Staff',
        'customer' => 'Customer (storefront)',
    ],

    'exchange_payment_method' => [
        'cod' => 'Cash on delivery',
        'online' => 'Online',
    ],

    'exchange_delivery_bearer' => [
        'customer' => 'Customer',
        'partner' => 'Partner',
        'banij' => 'Banij',
    ],

    'return_party' => [
        'partner' => 'Partner',
        'banij' => 'Banij',
    ],

    'return_reason' => [
        'damaged' => 'Arrived damaged',
        'wrong_item' => 'Wrong item sent',
        'not_as_described' => 'Not as described',
        'missing_parts' => 'Parts missing',
        'changed_mind' => 'Changed their mind',
        'other' => 'Something else',
    ],

    'return_refund_state' => [
        'not_required' => 'No refund',
        'pending' => 'Refund pending',
        'completed' => 'Refunded',
        'failed' => 'Refund failed',
        'manual_review' => 'Needs manual settlement',
    ],
    'support_ticket' => [
        'open' => 'Open',
        'in_progress' => 'In progress',
        'awaiting_reply' => 'Awaiting reply',
        'resolved' => 'Resolved',
        'closed' => 'Closed',
    ],
    'support_priority' => [
        'low' => 'Low',
        'normal' => 'Normal',
        'high' => 'High',
        'urgent' => 'Urgent',
    ],

    // Features staff may restrict for one account (D137).
    'restricted_feature' => [
        'wholesale_ordering' => 'Wholesale Ordering',
        'partner_selling' => 'Partner Selling',
        'website_management' => 'Website Management',
        'storefront_access' => 'Storefront Access',
        'product_publishing' => 'Product Publishing',
        'product_management' => 'Product Management',
        'manual_order_creation' => 'Manual Order Creation',
        'order_modification' => 'Order Modification',
        'my_products' => 'My Products',
        'wallet_withdrawal' => 'Wallet Withdrawal',
        'content_library' => 'Content Library',
        'coupon_management' => 'Coupon Management',
        'team_management' => 'Team Management',
        'product_submission' => 'Product Submission',
        'product_modification' => 'Product Modification',
        'price_modification' => 'Price Modification',
        'stock_management' => 'Stock Management',
        'product_supply' => 'Product Supply',
        'withdrawal_requests' => 'Withdrawal Requests',
        'order_placement' => 'Order Placement',
        'cash_on_delivery' => 'Cash on Delivery',
        'coupon_usage' => 'Coupon Usage',
    ],
    'supplier_fulfilment_commitment' => [
        'awaiting_confirmation' => 'Awaiting acceptance',
        'confirmed' => 'Accepted',
        'preparing' => 'Preparing',
        'ready' => 'Ready for pickup',
        'handed_over' => 'Handed over',
        'under_verification' => 'Under verification',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'completed' => 'Completed',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
    ],
];
