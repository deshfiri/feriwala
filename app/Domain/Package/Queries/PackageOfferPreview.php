<?php

namespace App\Domain\Package\Queries;

use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Data\PackageDiscount;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageChangePlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What partners would pay with a discount that is still being typed (D156): a new
 * one, and one moving up from each smaller package on sale, held at its regular
 * price with all of its time left.
 *
 * Asked of the same price and the same planner that charge them, so what staff see
 * here is what is taken. Writes nothing.
 */
class PackageOfferPreview
{
    public function __construct(protected PackageChangePlanner $planner) {}

    /**
     * @param  Collection<int, Package>  $packages
     * @return list<array{package: string, registration: array<string, mixed>|null, upgrades: list<array<string, mixed>>}>
     */
    public function handle(Collection $packages, ?PackageDiscount $registration, ?PackageDiscount $upgrade): array
    {
        $at = CarbonImmutable::now();
        $onSale = $upgrade === null ? collect() : Package::query()->publiclyListed()->with(['features', 'charges'])->get();

        return array_values($packages->map(function (Package $package) use ($registration, $upgrade, $onSale, $at) {
            $offered = (clone $package)->fill([
                'offer_enabled' => true,
                'offer_registration_percent' => $registration?->percent,
                'offer_registration_amount' => $registration?->amount,
                'offer_upgrade_percent' => $upgrade?->percent,
                'offer_upgrade_amount' => $upgrade?->amount,
                'offer_starts_at' => $at,
                'offer_ends_at' => null,
            ]);

            return [
                'package' => $package->name,
                'registration' => $registration === null ? null : $this->figures($offered->price(CouponPurchase::Activation, $at)),
                'upgrades' => array_values($onSale
                    ->map(function (Package $held) use ($offered, $at): ?array {
                        // Null for a move that is not up.
                        $price = $this->planner->plan($this->heldBy($held, $at), $offered, [], $at)->price;

                        return $price === null ? null : ['from' => $held->name, ...$this->figures($price)];
                    })
                    ->filter()
                    ->all()),
            ];
        })->all());
    }

    /** A partner who bought this package today, never saved. */
    protected function heldBy(Package $package, CarbonImmutable $at): UserPackage
    {
        return (new UserPackage)->forceFill([
            'package_id' => $package->id,
            'status' => UserPackageStatus::Active,
            'started_at' => $at,
            'expires_at' => $package->validity_days === null ? null : $at->addDays($package->validity_days),
            'paid_fee' => $package->fee,
            'currency_code' => $package->currency_code,
            'terms' => SubscriptionTerms::capture($package)->toArray(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function figures(PackagePrice $price): array
    {
        return [
            'regular' => $price->regular->jsonSerialize(),
            // Null when the discount is as big as what there is to pay, and so not used.
            'price' => $price->isOnOffer() ? $price->payable->jsonSerialize() : null,
            'percent_off' => PackagePrice::percentOff($price->regular, $price->payable),
        ];
    }
}
