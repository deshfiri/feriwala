<?php

namespace App\Domain\Restriction\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * One feature staff may stop for a single account, or a customer's number,
 * without suspending it (D137).
 *
 * Each blocks only **new** activity of its kind. Nothing here cancels an
 * order, unpublishes a product, removes a package, holds a refund or a
 * settlement, or touches a balance: what is already under way finishes the
 * way it always would.
 */
enum RestrictedFeature: string
{
    use HasTranslatedLabel;

    // A partner's.
    case WholesaleOrdering = 'wholesale_ordering';
    case PartnerSelling = 'partner_selling';
    case WebsiteManagement = 'website_management';
    case StorefrontAccess = 'storefront_access';
    case ProductPublishing = 'product_publishing';
    case ProductManagement = 'product_management';
    case ManualOrderCreation = 'manual_order_creation';
    case OrderModification = 'order_modification';
    case MyProducts = 'my_products';
    case WalletWithdrawal = 'wallet_withdrawal';
    case ContentLibrary = 'content_library';
    case CouponManagement = 'coupon_management';
    case TeamManagement = 'team_management';

    // A vendor's.
    case ProductSubmission = 'product_submission';
    case ProductModification = 'product_modification';
    case PriceModification = 'price_modification';
    case StockManagement = 'stock_management';
    case ProductSupply = 'product_supply';
    case WithdrawalRequests = 'withdrawal_requests';

    // A customer's, Banij-wide by mobile number.
    case OrderPlacement = 'order_placement';
    case CashOnDelivery = 'cash_on_delivery';
    case CouponUsage = 'coupon_usage';

    protected static function statusLabelGroup(): string
    {
        return 'restricted_feature';
    }

    public function forVendor(): bool
    {
        return in_array($this, self::vendorFeatures(), true);
    }

    public function forCustomer(): bool
    {
        return in_array($this, self::customerFeatures(), true);
    }

    /**
     * Stopping it reaches money or the public website, so staff confirm their
     * password before they apply, change or remove it.
     */
    public function isSensitive(): bool
    {
        return in_array($this, [self::WalletWithdrawal, self::StorefrontAccess, self::WithdrawalRequests], true);
    }

    /** What it stops, in a line for the staff panel. */
    public function description(): string
    {
        return __('restriction.features.'.$this->value);
    }

    /** @return list<self> */
    public static function partnerFeatures(): array
    {
        return array_values(array_filter(self::cases(), fn (self $feature) => ! $feature->forVendor() && ! $feature->forCustomer()));
    }

    /** @return list<self> */
    public static function vendorFeatures(): array
    {
        return [
            self::ProductSubmission, self::ProductModification, self::PriceModification,
            self::StockManagement, self::ProductSupply, self::WithdrawalRequests,
        ];
    }

    /** @return list<self> */
    public static function customerFeatures(): array
    {
        return [self::OrderPlacement, self::CashOnDelivery, self::CouponUsage];
    }
}
