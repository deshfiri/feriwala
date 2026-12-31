<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Package\Models\Package;
use App\Support\Money\Money;

/**
 * How much a coupon may take off a package without selling it below its
 * minimum selling price (D124).
 *
 *     floor     = the package's minimum selling price
 *     headroom  = price − floor
 *
 * and then, by what the coupon comes off:
 *
 * - **the package fee:** at most the headroom;
 * - **both fees:** the discount is shared between them in proportion to
 *   their size, so the package's share must stay within the headroom:
 *   at most headroom × (both fees ÷ package fee), rounded down;
 * - **the registration fee:** all of it. It is a fee of its own, not the
 *   package's price.
 *
 * and never more than the coupon can come off in this purchase.
 *
 * Banij keeps no fulfilment cost for a package, so the floor is the minimum
 * price alone; a cost is never assumed to be zero. A package with no minimum
 * price set takes no coupon at all until staff set one (Project Owner,
 * 2026-12-24), and one already priced below its minimum takes none either:
 * that is a pricing mistake for staff, listed on the coupon screen.
 *
 * What the partner is told never names the floor: only that the code cannot
 * be used on this package.
 */
class PackagePriceProtection
{
    /**
     * The most a coupon with this scope may take off this purchase, or null
     * when no coupon may be used on it at all.
     */
    public function room(PackagePurchase $purchase, CouponScope $scope): ?Money
    {
        $floor = $purchase->package->minimum_price;

        if ($floor === null || $purchase->price->lessThan($floor)) {
            return null;
        }

        $headroom = $purchase->price->minus($floor);

        $room = match ($scope) {
            CouponScope::RegistrationFee => $purchase->registrationFee,
            CouponScope::Fees => $this->sharedRoom($purchase, $headroom),
            default => $headroom->greaterThan($purchase->packageFee) ? $purchase->packageFee : $headroom,
        };

        $eligible = $purchase->eligible();

        return $room->greaterThan($eligible) ? $eligible : $room;
    }

    /**
     * Both fees: the package fee's share of the discount stays within the
     * headroom. Rounded down, so the package never goes a poisha below.
     */
    protected function sharedRoom(PackagePurchase $purchase, Money $headroom): Money
    {
        $packageFee = $purchase->packageFee;

        if (! $purchase->registrationFee->isPositive() || ! $packageFee->isPositive()) {
            return $headroom;
        }

        $room = bcdiv(bcmul($headroom->toDecimal(), $purchase->eligible()->toDecimal(), 12), $packageFee->toDecimal(), 2);

        return Money::fromDecimal($room, $headroom->currency);
    }

    /**
     * Whether a package can take a coupon at all, read for the staff screen:
     * `missing` without a minimum price, `below` when its own fee
     * or running offer price (D156) is under it, null when it is fine.
     */
    public function problem(Package $package): ?string
    {
        if ($package->minimum_price === null) {
            return 'missing';
        }

        $lowest = $package->renewal_fee !== null && $package->renewal_fee->lessThan($package->fee)
            ? $package->renewal_fee
            : $package->fee;

        foreach (CouponPurchase::cases() as $purchase) {
            $today = $package->price($purchase)->payable;
            $lowest = $today->lessThan($lowest) ? $today : $lowest;
        }

        return $lowest->lessThan($package->minimum_price) ? 'below' : null;
    }
}
