<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Models\Package;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Restriction\Exceptions\FeatureRestricted;
use App\Http\Requests\Package\SavePackageOfferRequest;
use Carbon\CarbonImmutable;

/**
 * A package's offer as staff see it (D156), the same in the package list and
 * under Coupons.
 */
trait DescribesPackageOffers
{
    /**
     * Null when the package never had one. The dates come twice: written out to
     * read, and as the form's date box holds them, both in Banij's timezone.
     *
     * @return array<string, mixed>|null
     */
    protected function offerRow(Package $package): ?array
    {
        $status = PackagePrice::statusOf($package, CarbonImmutable::now());

        if ($status === null) {
            return null;
        }

        $forForm = fn (?CarbonImmutable $at) => $at?->setTimezone((string) config('app.timezone'))->format(SavePackageOfferRequest::MOMENT);

        return [
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_tone' => $status->tone(),
            'is_live' => $status->isLive(),
            'registration' => $this->discountRow($package, CouponPurchase::Activation),
            'upgrade' => $this->discountRow($package, CouponPurchase::Upgrade),
            'starts_at' => $forForm($package->offer_starts_at),
            'ends_at' => $forForm($package->offer_ends_at),
            'starts_label' => $package->offer_starts_at === null ? null : FeatureRestricted::when($package->offer_starts_at),
            'ends_label' => $package->offer_ends_at === null ? null : FeatureRestricted::when($package->offer_ends_at),
            'version' => ManagePackageOffer::version($package),
        ];
    }

    /**
     * What comes off in one kind of purchase: as typed, in words, and for a new
     * partner the price it comes to. An upgrade's price depends on the package held.
     *
     * @return array<string, mixed>|null
     */
    private function discountRow(Package $package, CouponPurchase $purchase): ?array
    {
        $discount = $package->discount($purchase);

        if ($discount === null) {
            return null;
        }

        $type = $discount->percent === null ? DiscountType::Fixed : DiscountType::Percentage;
        $price = $purchase === CouponPurchase::Activation ? $discount->priceAfter($package->fee) : null;

        return [
            'type' => $type->value,
            'value' => $discount->percent === null ? $discount->amount?->toDecimal() : PlatformFeeRates::shown($discount->percent),
            'label' => __('package.offer.off_value', [
                'value' => $discount->percent === null ? $discount->amount?->format() : PlatformFeeRates::shown($discount->percent).'%',
            ]),
            'price' => $price?->jsonSerialize(),
            'percent_off' => $price === null ? null : PackagePrice::percentOff($package->fee, $price),
        ];
    }
}
