/**
 * The ready-made reasons offered wherever a person has to say why they are
 * doing something — one list per kind of decision, so suspending an account
 * offers reasons to suspend and reactivating it reasons to reactivate, never
 * one general list for everything. Each key is a line in
 * `lang/*\/reasons.php` (`reasons.items.<key>`); anything not listed is
 * written by hand under "Other".
 */
export type ReasonContext =
    | 'generic'
    | 'restriction_apply'
    | 'restriction_change'
    | 'product'
    | 'product_trash'
    | 'product_delete'
    | 'account'
    | 'account_type'
    | 'package_assign'
    | 'account_complete'
    | 'supplier_complete'
    | 'account_create'
    | 'supplier_create'
    | 'account_details'
    | 'kyc_upload'
    | 'kyc_update_request'
    | 'kyc_request_withdraw'
    | 'sign_in_lock'
    | 'sign_in_unlock'
    | 'account_suspend'
    | 'account_reactivate'
    | 'account_close'
    | 'account_reopen'
    | 'activation_hold'
    | 'activation_corrections'
    | 'activation_suspend'
    | 'stock'
    | 'stock_allocate'
    | 'stock_release'
    | 'reservation_enforcement'
    | 'reservation_release'
    | 'reservation_extend'
    | 'order'
    | 'order_allocation'
    | 'order_cancel'
    | 'partner_order_cancel'
    | 'partner_wholesale_cancel'
    | 'support_close'
    | 'return'
    | 'payment_manual'
    | 'wallet'
    | 'wallet_rules'
    | 'wallet_convert'
    | 'wallet_reverse'
    | 'partner_due_add'
    | 'partner_payable_adjust'
    | 'partner_payable_cancel'
    | 'withdrawal'
    | 'withdrawal_reject'
    | 'supplier'
    | 'offer_capacity'
    | 'offer_price'
    | 'offer_suspend'
    | 'offer_reactivate'
    | 'offer_stock'
    | 'listing_review'
    | 'kyc'
    | 'kyc_send_back'
    | 'correction_general'
    | 'correction_business_name'
    | 'correction_mobile'
    | 'correction_email'
    | 'correction_address'
    | 'correction_domain'
    | 'access'
    | 'permission_change'
    | 'role_change'
    | 'staff_create'
    | 'staff_suspend'
    | 'staff_activate'
    | 'staff_roles'
    | 'referral'
    | 'referral_attach'
    | 'referral_commission'
    | 'referral_close'
    | 'sourcing'
    | 'storage'
    | 'website_status'
    | 'account_deletion_request'
    | 'package_cancel'
    | 'contact_confirm'
    | 'set_password'
    | 'label_reissue'
    | 'courier_not_booked'
    | 'case_write_off'
    | 'activation_review'
    | 'shipment_status'
    | 'shipment_reference'
    | 'profit_hold_release'
    | 'profit_correction'
    | 'log_purge'
    | 'order_revision'
    | 'order_amend'
    | 'order_status'
    | 'fulfilment_change'
    | 'supplier_ready_date'
    | 'website_delete'
    | 'website_domain_suspend'
    | 'store_disconnect'
    | 'credential_revoke'
    | 'data_erasure'
    | 'withdrawal_failed';

export const REASON_PRESETS: Record<ReasonContext, string[]> = {
    generic: [
        'data_entry_error',
        'correction',
        'duplicate',
        'requested_by_manager',
        'policy_decision',
        'verified_ok',
        'no_longer_needed',
        'test_data',
    ],
    product: [
        'ready_for_sale',
        'content_approved',
        'added_by_mistake',
        'duplicate_product',
        'discontinued_by_supplier',
        'out_of_stock_long_term',
        'quality_issue',
        'seasonal_end',
        'replaced_by_new_product',
        'pricing_review_done',
    ],
    product_trash: [
        'discontinued_by_supplier',
        'duplicate_product',
        'added_by_mistake',
        'replaced_by_new_product',
        'quality_issue',
        'prohibited_item',
        'legal_request',
    ],
    product_delete: [
        'added_by_mistake',
        'duplicate_product',
        'test_data',
        'never_sold',
        'legal_request',
    ],
    account: [
        'documents_verified',
        'documents_incomplete',
        'suspicious_activity',
        'policy_violation',
        'requested_by_owner',
        'payment_overdue',
        'issue_resolved',
        'data_correction',
    ],
    account_type: [
        'eligibility_reviewed',
        'partner_requested_type_change',
        'conditions_met',
        'conditions_breached',
        'data_correction',
    ],
    package_assign: [
        'manual_payment_received',
        'complimentary_package',
        'package_upgrade_requested',
        'migrated_from_old_plan',
        'promotional_offer',
        'data_correction',
    ],
    account_complete: [
        'payment_received_offline',
        'verified_in_person',
        'assisted_onboarding',
        'signup_system_error',
    ],
    supplier_complete: [
        'verified_in_person',
        'assisted_onboarding',
        'onboarded_in_person',
        'signup_system_error',
    ],
    account_create: [
        'onboarded_in_person',
        'requested_by_sales',
        'cannot_self_register',
        'migrated_from_old_system',
    ],
    supplier_create: [
        'onboarded_in_person',
        'requested_by_sourcing',
        'cannot_self_register',
        'migrated_from_old_system',
    ],
    account_details: [
        'holder_requested_change',
        'typo_correction',
        'matches_documents',
        'contact_details_changed',
        'data_correction',
    ],
    kyc_upload: [
        'docs_sent_by_customer',
        'customer_visited_office',
        'customer_cannot_upload',
        'replacing_unclear_document',
    ],
    kyc_update_request: [
        'document_expired',
        'details_changed',
        'documents_unclear',
        'periodic_review',
        'compliance_requirement',
        'suspicious_activity',
    ],
    kyc_request_withdraw: [
        'documents_received',
        'requested_in_error',
        'no_longer_required',
        'duplicate_request',
    ],
    sign_in_lock: [
        'suspicious_sign_in',
        'credentials_compromised',
        'device_lost',
        'requested_by_owner',
        'security_review',
    ],
    sign_in_unlock: [
        'identity_confirmed',
        'security_review_complete',
        'issue_resolved',
        'requested_by_owner',
    ],
    // Stopping single features of an account, and changing or ending that (D137).
    restriction_apply: [
        'policy_violation',
        'suspicious_activity',
        'fraud_suspected',
        'payment_overdue',
        'kyc_outstanding',
        'chargebacks_or_disputes',
    ],
    restriction_change: [
        'issue_resolved',
        'data_correction',
        'requested_by_owner',
        'policy_violation',
    ],
    account_suspend: [
        'policy_violation',
        'suspicious_activity',
        'fraud_suspected',
        'payment_overdue',
        'kyc_outstanding',
        'chargebacks_or_disputes',
        'requested_by_owner',
    ],
    account_reactivate: [
        'issue_resolved',
        'payment_received',
        'appeal_accepted',
        'verification_completed',
        'suspended_by_mistake',
    ],
    account_close: [
        'requested_by_owner',
        'duplicate_account',
        'policy_violation',
        'fraud_suspected',
    ],
    account_reopen: [
        'requested_by_owner',
        'appeal_accepted',
        'issue_resolved',
        'closed_by_mistake',
    ],
    activation_hold: [
        'awaiting_payment_confirmation',
        'documents_under_review',
        'more_information_needed',
        'suspicious_signup',
        'awaiting_manager_approval',
    ],
    activation_corrections: [
        'documents_unclear',
        'details_mismatch',
        'document_expired',
        'missing_document',
        'more_information_needed',
    ],
    activation_suspend: [
        'fake_documents_suspected',
        'fraud_suspected',
        'duplicate_account',
        'policy_violation',
        'suspicious_signup',
    ],
    stock: [
        'stocktake_correction',
        'damaged_goods',
        'expired_goods',
        'lost_goods',
        'returned_stock',
        'supplier_receipt',
        'warehouse_transfer',
        'data_entry_error',
    ],
    stock_allocate: [
        'partner_order_allocation',
        'reserved_for_campaign',
        'rebalancing_stock',
        'data_correction',
    ],
    stock_release: [
        'allocation_expired',
        'partner_cancelled',
        'stock_needed_elsewhere',
        'over_allocated',
        'data_correction',
    ],
    reservation_enforcement: [
        'system_maintenance',
        'stock_audit',
        'incident_response',
        'policy_change',
    ],
    reservation_release: [
        'customer_cancelled',
        'payment_not_received',
        'stock_needed_elsewhere',
        'duplicate_reservation',
    ],
    reservation_extend: [
        'customer_needs_more_time',
        'payment_in_progress',
        'courier_issue',
        'manager_approved_extension',
    ],
    order: [
        'customer_request',
        'out_of_stock',
        'payment_issue',
        'address_issue',
        'fraud_suspected',
        'supplier_delay',
        'duplicate_order',
        'courier_issue',
        'best_source_confirmed',
    ],
    order_allocation: [
        'best_source_confirmed',
        'nearest_source',
        'lowest_cost_source',
        'supplier_reliability',
        'customer_deadline',
        'out_of_stock',
    ],
    order_cancel: [
        'customer_request',
        'out_of_stock',
        'payment_issue',
        'address_issue',
        'fraud_suspected',
        'duplicate_order',
        'price_error',
        'customer_unreachable',
    ],
    // A business cancelling its own storefront order: the customer's reasons, not staff's.
    partner_order_cancel: [
        'customer_changed_mind',
        'customer_unreachable',
        'address_issue',
        'ordered_by_mistake',
        'wrong_items',
        'duplicate_order',
    ],
    // A business cancelling stock it bought from Banij.
    partner_wholesale_cancel: [
        'ordered_by_mistake',
        'wrong_items',
        'customer_cancelled',
        'no_longer_needed',
        'delivery_too_slow',
        'duplicate_order',
    ],
    support_close: [
        'support_solved_myself',
        'support_no_longer_needed',
        'duplicate',
        'support_opened_by_mistake',
    ],
    return: [
        'wrong_item',
        'damaged_item',
        'not_as_described',
        'customer_changed_mind',
        'return_window_expired',
        'approved_after_inspection',
        'item_not_received',
    ],
    payment_manual: [
        'bank_transfer_confirmed',
        'gateway_confirmed_late',
        'gateway_callback_missing',
        'cash_received',
        'bank_reconciliation',
    ],
    wallet: [
        'manual_correction',
        'refund_issued',
        'promotion_credit',
        'chargeback',
        'duplicate_entry',
        'bank_reconciliation',
    ],
    wallet_rules: [
        'policy_change',
        'risk_review',
        'partner_category_change',
        'promotional_offer',
        'correction',
    ],
    wallet_convert: [
        'partner_requested',
        'policy_change',
        'promotion_credit',
        'manual_correction',
    ],
    wallet_reverse: [
        'duplicate_entry',
        'posted_in_error',
        'wrong_amount',
        'wrong_account',
        'chargeback',
    ],
    partner_due_add: [
        'due_unpaid_charge',
        'due_damaged_goods',
        'due_overpaid',
        'due_agreed_fee',
    ],
    partner_payable_adjust: [
        'due_more_owed',
        'due_part_paid_outside',
        'due_agreed_discount',
        'wrong_amount',
    ],
    partner_payable_cancel: [
        'due_paid_outside',
        'due_waived',
        'due_added_by_mistake',
    ],
    withdrawal: [
        'verified_and_paid',
        'insufficient_balance',
        'details_mismatch',
        'limit_exceeded',
        'suspected_fraud',
        'bank_failure',
    ],
    withdrawal_reject: [
        'bank_details_mismatch',
        'insufficient_balance',
        'limit_exceeded',
        'pending_obligation',
        'account_under_review',
        'suspected_fraud',
        'requested_by_account_holder',
    ],
    supplier: [
        'rate_agreed',
        'stock_updated',
        'quality_issue',
        'documents_verified',
        'documents_missing',
        'price_too_high',
        'duplicate_listing',
        'capacity_changed',
    ],
    offer_capacity: [
        'supplier_confirmed_capacity',
        'lead_time_changed',
        'seasonal_capacity',
        'capacity_changed',
        'data_correction',
    ],
    offer_price: [
        'supplier_price_change',
        'negotiated_rate',
        'rate_agreed',
        'market_price_change',
        'margin_review',
        'data_correction',
    ],
    offer_suspend: [
        'quality_issue',
        'supplier_unavailable',
        'late_deliveries',
        'stock_unreliable',
        'price_too_high',
    ],
    offer_reactivate: [
        'issue_resolved',
        'supplier_available_again',
        'quality_confirmed',
        'rate_agreed',
    ],
    offer_stock: [
        'supplier_stock_update',
        'stocktake_correction',
        'damaged_goods',
        'returned_stock',
        'data_correction',
    ],
    listing_review: [
        'details_complete',
        'content_approved',
        'images_unclear',
        'missing_information',
        'price_too_high',
        'duplicate_listing',
        'prohibited_item',
        'quality_issue',
    ],
    kyc: [
        'documents_clear',
        'documents_unclear',
        'details_mismatch',
        'document_expired',
        'face_not_matching',
        'fake_documents_suspected',
        'more_information_needed',
    ],
    // One KYC item sent back: the applicant reads it, so each says what to do.
    kyc_send_back: [
        'photo_blurred',
        'document_cut_off',
        'wrong_document',
        'document_expired_resend',
        'details_not_matching',
    ],
    correction_general: [
        'detail_incomplete',
        'detail_unclear',
        'details_not_matching',
    ],
    correction_business_name: [
        'business_name_unclear',
        'business_name_shop_sign',
        'business_name_not_allowed',
    ],
    correction_mobile: [
        'mobile_unreachable',
        'mobile_not_theirs',
        'mobile_use_business',
    ],
    correction_email: [
        'email_bounced',
        'email_mistyped',
        'email_not_theirs',
        'email_use_business',
    ],
    correction_address: [
        'address_incomplete',
        'address_not_found',
        'address_area_wrong',
    ],
    correction_domain: [
        'domain_taken',
        'domain_not_suitable',
        'domain_misspelled',
    ],
    access: [
        'role_change',
        'new_responsibility',
        'left_the_team',
        'security_review',
        'requested_by_manager',
    ],
    permission_change: [
        'new_feature_access',
        'security_review',
        'audit_requirement',
        'team_restructure',
        'correction',
    ],
    role_change: [
        'new_responsibility',
        'team_restructure',
        'security_review',
        'audit_requirement',
        'correction',
    ],
    staff_create: [
        'new_hire',
        'temporary_access',
        'contractor_access',
        'new_responsibility',
    ],
    staff_suspend: [
        'left_the_team',
        'extended_leave',
        'security_review',
        'policy_violation',
        'credentials_compromised',
    ],
    staff_activate: [
        'returned_to_work',
        'security_review_complete',
        'suspended_by_mistake',
    ],
    staff_roles: [
        'role_change',
        'promotion',
        'new_responsibility',
        'security_review',
        'requested_by_manager',
    ],
    referral: [
        'plan_update',
        'policy_change',
        'campaign_start',
        'correction',
        'fraud_review',
    ],
    referral_attach: [
        'referral_missed_at_signup',
        'partner_requested',
        'correction',
        'migrated_from_old_system',
    ],
    referral_commission: [
        'order_returned_or_cancelled',
        'duplicate_commission',
        'fraud_review',
        'correction',
    ],
    referral_close: [
        'campaign_ended',
        'budget_exhausted',
        'policy_change',
        'fraud_review',
    ],
    sourcing: [
        'same_product_other_supplier',
        'duplicate_listing',
        'wrong_match',
        'variant_mismatch',
        'catalogue_cleanup',
    ],
    storage: [
        'provider_change',
        'key_rotation',
        'cost_review',
        'performance_tuning',
        'security_review',
    ],
    website_status: [
        'payment_overdue',
        'renewal_received',
        'policy_violation',
        'maintenance_window',
        'requested_by_partner',
        'domain_issue',
        'issue_resolved',
    ],
    account_deletion_request: [
        'closing_business',
        'switching_platform',
        'too_expensive',
        'not_using_anymore',
        'privacy_concern',
        'poor_experience',
    ],
    package_cancel: [
        'closing_business',
        'too_expensive',
        'not_using_anymore',
        'switching_platform',
        'temporary_pause',
        'poor_experience',
    ],
    contact_confirm: [
        'verified_by_phone_call',
        'verified_in_person',
        'code_not_arriving',
        'cannot_receive_code',
    ],
    set_password: [
        'customer_requested_reset',
        'cannot_access_email',
        'assisted_onboarding',
        'account_recovery',
    ],
    label_reissue: [
        'label_damaged',
        'label_lost',
        'wrong_details_on_label',
        'courier_requested_reissue',
        'parcel_repacked',
    ],
    courier_not_booked: [
        'booking_failed_at_courier',
        'booked_by_mistake',
        'courier_cancelled_booking',
        'duplicate_booking',
    ],
    case_write_off: [
        'loss_confirmed',
        'cost_exceeds_recovery',
        'courier_claim_rejected',
        'customer_unreachable',
        'manager_approved_write_off',
    ],
    activation_review: [
        'documents_verified',
        'documents_unclear',
        'details_mismatch',
        'missing_document',
        'fake_documents_suspected',
        'more_information_needed',
    ],
    shipment_status: [
        'courier_confirmed_by_phone',
        'tracking_not_updating',
        'courier_portal_shows_status',
        'customer_confirmed_receipt',
        'data_correction',
    ],
    shipment_reference: [
        'booked_on_courier_portal',
        'sync_failed',
        'correcting_wrong_reference',
    ],
    profit_hold_release: [
        'hold_reviewed_ok',
        'dispute_resolved',
        'cost_verified',
        'return_closed',
    ],
    profit_correction: [
        'cost_corrected',
        'delivery_charge_corrected',
        'return_adjustment',
        'data_correction',
    ],
    log_purge: [
        'retention_policy',
        'storage_cleanup',
        'legal_requirement',
        'test_data',
    ],
    order_revision: [
        'customer_changed_address',
        'customer_changed_items',
        'price_corrected',
        'typo_correction',
        'courier_requirement',
    ],
    order_amend: [
        'customer_requested_change',
        'out_of_stock',
        'price_corrected',
        'quantity_corrected',
    ],
    order_status: [
        'courier_confirmed_status',
        'customer_confirmed_receipt',
        'failed_delivery',
        'customer_unreachable',
        'address_issue',
        'returned_to_sender',
        'data_correction',
    ],
    fulfilment_change: [
        'supplier_delay',
        'stock_shortage',
        'quality_check_failed',
        'courier_issue',
        'customer_requested_later',
    ],
    supplier_ready_date: [
        'waiting_for_stock',
        'production_delay',
        'quality_check',
        'transport_delay',
        'holiday_closure',
    ],
    website_delete: [
        'requested_by_partner',
        'created_by_mistake',
        'duplicate_website',
        'package_ended',
        'policy_violation',
    ],
    website_domain_suspend: [
        'dns_misconfigured',
        'domain_expired',
        'security_issue',
        'requested_by_partner',
        'policy_violation',
    ],
    store_disconnect: [
        'requested_by_partner',
        'moving_to_new_host',
        'security_issue',
        'store_closed',
        'reconnecting_store',
    ],
    credential_revoke: [
        'credential_leaked',
        'key_rotation',
        'store_closed',
        'unused_credential',
        'security_review',
    ],
    data_erasure: [
        'erasure_requested_by_owner',
        'retention_period_ended',
        'legal_requirement',
    ],
    withdrawal_failed: [
        'bank_rejected_transfer',
        'wrong_account_number',
        'account_closed',
        'gateway_error',
        'returned_by_bank',
    ],
};

/**
 * Where a reason is demanded rather than optional: who can do what, an
 * account's standing, money moved by hand, and anything that cannot be
 * undone or that a customer or partner asked for in writing. Everywhere else the server
 * fills in "No reason given." when it is left out.
 */
export const SECURITY_REASON_CONTEXTS: ReasonContext[] = [
    'access',
    'permission_change',
    'role_change',
    'staff_create',
    'staff_suspend',
    'staff_activate',
    'staff_roles',
    'account',
    'account_type',
    'package_assign',
    'account_complete',
    'supplier_complete',
    'account_create',
    'supplier_create',
    'account_details',
    'kyc_upload',
    'kyc_update_request',
    'kyc_request_withdraw',
    'sign_in_lock',
    'sign_in_unlock',
    'account_suspend',
    'account_reactivate',
    'account_close',
    'account_reopen',
    'restriction_apply',
    'restriction_change',
    'activation_hold',
    'activation_suspend',
    'wallet',
    'wallet_rules',
    'wallet_convert',
    'wallet_reverse',
    // A payment marked settled by hand: the server asks why (10 letters at least).
    'payment_manual',
    'partner_due_add',
    'partner_payable_adjust',
    'partner_payable_cancel',
    'account_deletion_request',
    // A partner closing their own support ticket: the server asks why.
    'support_close',
    'package_cancel',
    'contact_confirm',
    'set_password',
    'label_reissue',
    'courier_not_booked',
    'shipment_status',
    'shipment_reference',
    'log_purge',
    'fulfilment_change',
    'supplier_ready_date',
    'website_delete',
    'website_domain_suspend',
    'store_disconnect',
    'credential_revoke',
    'data_erasure',
];
