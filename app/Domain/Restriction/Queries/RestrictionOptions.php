<?php

namespace App\Domain\Restriction\Queries;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;

/**
 * Which restrictions staff are offered for an account (D137): only what it
 * can use, by its package and what it already has. A partner with no website
 * is not offered Storefront Access; one whose package has no wholesale is not
 * offered Wholesale Ordering. A feature already restricted is always offered,
 * so it can still be changed or removed after the package moved on.
 */
class RestrictionOptions
{
    public function __construct(
        protected Entitlements $entitlements,
    ) {}

    /**
     * Whether this account can carry restrictions at all: a partner once
     * activated and not closed, a vendor approved or suspended, and any
     * customer's number. One still applying has nothing to restrict.
     */
    public function mayRestrict(BusinessAccount|Supplier|RestrictedCustomer $subject): bool
    {
        if ($subject instanceof RestrictedCustomer) {
            return true;
        }

        if ($subject instanceof Supplier) {
            return in_array($subject->status, [SupplierStatus::Approved, SupplierStatus::Suspended], true);
        }

        return $subject->activated_at !== null && $subject->status !== AccountStatus::Closed;
    }

    /**
     * @return list<RestrictedFeature>
     */
    public function offeredFor(BusinessAccount|Supplier|RestrictedCustomer $subject): array
    {
        $open = FeatureRestriction::query()->of($subject)->whereNull('ended_at')->pluck('feature')
            ->map(fn ($feature) => $feature instanceof RestrictedFeature ? $feature : RestrictedFeature::from((string) $feature))
            ->all();

        $features = match (true) {
            $subject instanceof Supplier => RestrictedFeature::vendorFeatures(),
            $subject instanceof RestrictedCustomer => RestrictedFeature::customerFeatures(),
            default => array_values(array_filter(
                RestrictedFeature::partnerFeatures(),
                fn (RestrictedFeature $feature) => $this->appliesToPartner($subject, $feature),
            )),
        };

        return array_values(array_filter(
            RestrictedFeature::cases(),
            fn (RestrictedFeature $feature) => in_array($feature, $features, true) || in_array($feature, $open, true),
        ));
    }

    protected function appliesToPartner(BusinessAccount $account, RestrictedFeature $feature): bool
    {
        $wholesale = $this->entitlements->allows($account, PackageFeature::WholesaleEnabled);
        $partnerSelling = $this->entitlements->allows($account, PackageFeature::PartnerSellingEnabled);

        return match ($feature) {
            RestrictedFeature::WholesaleOrdering => $wholesale,
            RestrictedFeature::PartnerSelling => $partnerSelling,
            RestrictedFeature::MyProducts => $wholesale || $this->hasWholesaleOrders($account),
            RestrictedFeature::ContentLibrary => $wholesale || $partnerSelling,
            RestrictedFeature::WebsiteManagement,
            RestrictedFeature::StorefrontAccess,
            RestrictedFeature::ProductPublishing,
            RestrictedFeature::ProductManagement,
            RestrictedFeature::CouponManagement => $this->hasWebsite($account),
            // A manual order needs no storefront, only Partner Selling (D144).
            RestrictedFeature::ManualOrderCreation => $partnerSelling || $this->hasWebsite($account),
            RestrictedFeature::TeamManagement => $this->allowsStaff($account),
            RestrictedFeature::OrderModification,
            RestrictedFeature::WalletWithdrawal => true,
            default => false,
        };
    }

    protected function hasWebsite(BusinessAccount $account): bool
    {
        return $this->entitlements->allows($account, PackageFeature::DedicatedWebsite)
            || Website::query()
                ->where('business_account_id', $account->id)
                ->where('status', '!=', WebsiteStatus::Closed->value)
                ->exists();
    }

    /** A staff allowance above none; no figure is unlimited, on a package that is there. */
    protected function allowsStaff(BusinessAccount $account): bool
    {
        $limit = $this->entitlements->limit($account, PackageFeature::StaffLimit);

        return $limit === null ? $this->entitlements->activePackage($account) !== null : $limit > 0;
    }

    protected function hasWholesaleOrders(BusinessAccount $account): bool
    {
        return Order::query()
            ->where('business_account_id', $account->id)
            ->where('source', OrderSource::ErpWholesale)
            ->exists();
    }
}
