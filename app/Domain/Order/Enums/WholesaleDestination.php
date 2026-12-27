<?php

namespace App\Domain\Order\Enums;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;

/**
 * Where an ERP wholesale purchase goes, chosen at checkout (D34, amended
 * 2026-12-14 by the Project Owner).
 *
 * Stamped once on the order and never changed. An order placed before the
 * choice existed has none and is handled as it always was.
 */
enum WholesaleDestination: string
{
    /**
     * Kept at Banij Warehouse as the Partner's own stock: My Products, sold
     * through their storefront, never shipped to them by this order.
     */
    case Warehouse = 'warehouse';

    /** Delivered to the Partner's address: an ordinary purchase, not their stock. */
    case Address = 'address';

    public function label(): string
    {
        return __('wholesale.checkout.destination.'.$this->value.'.label');
    }

    public function storesStock(): bool
    {
        return $this === self::Warehouse;
    }

    /**
     * The choices an account has. Stored stock is sold from a website, so
     * storing at Banij Warehouse needs Partner Selling; a wholesale-only
     * package (D136) has its purchases delivered.
     *
     * @return list<self>
     */
    public static function availableFor(BusinessAccount $account): array
    {
        return app(Entitlements::class)->allows($account, PackageFeature::PartnerSellingEnabled)
            ? self::cases()
            : [self::Address];
    }

    /**
     * Where the purchase goes: the choice made, if the account has it, and
     * delivered otherwise, as every purchase was before the choice existed.
     */
    public static function resolveFor(?self $chosen, BusinessAccount $account): self
    {
        return $chosen !== null && in_array($chosen, self::availableFor($account), true)
            ? $chosen
            : self::Address;
    }

    /**
     * The values an account may send.
     *
     * @return list<string>
     */
    public static function valuesFor(BusinessAccount $account): array
    {
        return array_map(fn (self $option) => $option->value, self::availableFor($account));
    }
}
