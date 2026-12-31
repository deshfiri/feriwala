<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Models\Package;
use App\Support\Money\Money;

/**
 * One package purchase a coupon might come off (D124), whichever of the four
 * it is, in the figures a coupon is worked out against.
 *
 * - `registrationFee` and `packageFee` are what a coupon can come off, by its
 *   scope. An upgrade's package fee is what is still owed after the credit
 *   for unused time, so a coupon never eats into a credit the partner already
 *   paid for. A renewal has no registration fee.
 * - `price` is the package's own fee in this purchase, before tax, deposits and
 *   charges: the minimum selling price is held against it. The registration
 *   fee is a fee of its own, not the package's price. An upgrade's price is
 *   the new package's whole fee: the credit is money Banij was already paid
 *   for it.
 */
final readonly class PackagePurchase
{
    public function __construct(
        public CouponPurchase $kind,
        public Package $package,
        public Money $registrationFee,
        public Money $packageFee,
        public Money $price,
    ) {}

    public static function activation(Package $package, Money $registrationFee, Money $packageFee): self
    {
        return new self(CouponPurchase::Activation, $package, $registrationFee, $packageFee, $packageFee);
    }

    /**
     * @param  Money  $grossFee  the new package's whole fee, an offer taken off
     * @param  Money  $payable  what is owed for it after the credit and the offer
     */
    public static function upgrade(Package $package, Money $grossFee, Money $payable): self
    {
        return new self(CouponPurchase::Upgrade, $package, Money::zero($grossFee->currency), $payable, $grossFee);
    }

    public static function renewal(Package $package, Money $fee, bool $afterExpiry): self
    {
        return new self(
            $afterExpiry ? CouponPurchase::Reactivation : CouponPurchase::Renewal,
            $package,
            Money::zero($fee->currency),
            $fee,
            $fee,
        );
    }

    /** All a coupon could come off. */
    public function eligible(): Money
    {
        return $this->registrationFee->plus($this->packageFee);
    }
}
