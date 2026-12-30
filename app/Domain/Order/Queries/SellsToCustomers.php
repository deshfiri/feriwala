<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Models\Website;

/**
 * Whether a business sells to customers, or only buys at wholesale: the
 * dashboard's rule (D136), Partner Selling in its package or a website of its
 * own. One that only buys is shown nothing of storefronts, not even for customer
 * orders from before (owner, 2026-12-30): they stay on record, open at their own
 * address, and are listed again when its package sells again.
 *
 * The one answer the menu and the Orders pages use, so they never disagree.
 */
class SellsToCustomers
{
    public function __construct(
        protected Entitlements $entitlements,
    ) {}

    public function allows(BusinessAccount $account): bool
    {
        return $this->entitlements->allows($account, PackageFeature::PartnerSellingEnabled)
            || Website::accountHasOpen((int) $account->id);
    }
}
