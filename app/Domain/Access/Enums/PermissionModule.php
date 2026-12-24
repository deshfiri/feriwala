<?php

namespace App\Domain\Access\Enums;

use App\Domain\Access\PermissionCatalogue;

/**
 * The subjects a permission can apply to, one per core module (§3).
 *
 * Not every verb makes sense for every module — `adjust_wallet` on the CMS is
 * meaningless, and generating it would produce a permission list nobody can
 * audit. {@see PermissionCatalogue} holds the matrix of which
 * verbs each module actually accepts.
 */
enum PermissionModule: string
{
    case Cms = 'cms';
    case Account = 'account';
    case Kyc = 'kyc';

    /** Reusable, versioned KYC verification batches (D30). */
    case KycBatch = 'kyc_batch';
    case Package = 'package';
    case Payment = 'payment';
    case Wallet = 'wallet';
    case Ledger = 'ledger';
    case Catalog = 'catalog';
    case Inventory = 'inventory';
    case Wholesale = 'wholesale';
    case PartnerSelling = 'partner_selling';
    case Website = 'website';
    case Order = 'order';
    case Fulfillment = 'fulfillment';
    case Courier = 'courier';
    case Commission = 'commission';
    case Referral = 'referral';
    case Withdrawal = 'withdrawal';
    case Settlement = 'settlement';
    case Notification = 'notification';
    case Sms = 'sms';
    case Report = 'report';
    case Access = 'access';
    case Seo = 'seo';
    case Backup = 'backup';
    case Audit = 'audit';
    case System = 'system';
    case Integration = 'integration';

    // The Supplier account domain (D25). `SupplierKyc`'s value deliberately
    // carries a dot — `supplier.kyc.view` — so the composed permission name
    // matches the batch's specified literal strings exactly; nothing in the
    // permission pipeline (Spatie, the seeder, PermissionCatalogue) parses
    // module names, so this is a safe, ordinary string.
    case Supplier = 'supplier';
    case SupplierKyc = 'supplier.kyc';
    case SupplierListing = 'supplier_listing';
    case SupplierPricing = 'supplier_pricing';
    case SupplierStock = 'supplier_stock';

    /** What Banij owes a Supplier for allocated order lines (D25, P13-22). */
    case SupplierPayable = 'supplier_payable';

    /** Weight-tier delivery-charge rules and their global settings (beta-critical batch, Commit 2). */
    case DeliverySettings = 'delivery_settings';

    /** Which catalogue products can fulfil one another's orders (Product Sourcing Groups). */
    case SourcingGroup = 'sourcing_group';

    /** Content written once and released to chosen Products (Content Library). */
    case ContentLibrary = 'content_library';

    /** Banij's package and wholesale coupons (Coupon Management, D124). */
    case Coupon = 'coupon';

    /** Learning videos Banij publishes for every Partner (Learning Center, decided 2026-12-14). */
    case LearningCenter = 'learning_center';

    /** Which Suppliers actually have which Product (Product supplier assignments). */
    case ProductSupplier = 'product_supplier';

    /**
     * The return, exchange and damage cases (D35). Platform staff only: a Partner
     * sees their own cases through the account policy, never through these, and the
     * ordered `Gate::before` refuses them to any business identity.
     */
    case ReturnCase = 'return';
    case Exchange = 'exchange';
    case Damage = 'damage';

    /** Risky orders, the blacklist and whitelist, and what stops an order (D47). Platform staff only. */
    case FraudProtection = 'fraud_protection';

    /**
     * Partner support tickets. `view` sees tickets in one's own departments or
     * assigned to one; `assign` (supervisors) sees every ticket and routes them.
     */
    case Support = 'support';

    public function label(): string
    {
        return match ($this) {
            self::Cms => 'Landing page & CMS',
            self::Account => 'Accounts',
            self::Kyc => 'KYC',
            self::KycBatch => 'Verification requirements',
            self::Package => 'Packages',
            self::Payment => 'Payments',
            self::Wallet => 'Wallets',
            self::Ledger => 'Financial ledger',
            self::Catalog => 'Product catalog',
            self::Inventory => 'Inventory',
            self::Wholesale => 'Wholesale',
            self::PartnerSelling => 'Partner Selling',
            self::Website => 'Partner websites',
            self::Order => 'Orders',
            self::Fulfillment => 'Fulfillment',
            self::Courier => 'Couriers',
            self::Commission => 'Commissions',
            self::Referral => 'Partner Network',
            self::Withdrawal => 'Withdrawals',
            self::Settlement => 'COD & settlement',
            self::Notification => 'Notifications',
            self::Sms => 'SMS',
            self::Report => 'Reports',
            self::Access => 'Roles & permissions',
            self::Seo => 'SEO',
            self::Backup => 'Backups',
            self::Audit => 'Audit logs',
            self::System => 'System & monitoring',
            self::Integration => 'Integrations',
            self::Supplier => 'Vendors',
            self::SupplierKyc => 'Vendor KYC',
            self::SupplierListing => 'Vendor listings',
            self::SupplierPricing => 'Vendor pricing',
            self::SupplierStock => 'Vendor stock',
            self::SupplierPayable => 'Vendor payables',
            self::DeliverySettings => 'Delivery charge settings',
            self::SourcingGroup => 'Product sourcing groups',
            self::ContentLibrary => 'Content library',
            self::Coupon => 'Coupons',
            self::LearningCenter => 'Learning Center',
            self::ProductSupplier => 'Product vendors',
            self::ReturnCase => 'Returns',
            self::Exchange => 'Exchanges',
            self::Damage => 'Damages',
            self::FraudProtection => 'Fraud protection',
            self::Support => 'Support tickets',
        };
    }
}
