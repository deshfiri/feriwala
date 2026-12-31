<?php

namespace App\Domain\Package\Data;

use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Enums\PackageOfferStatus;
use App\Domain\Package\Models\Package;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a package costs in one purchase at one moment (D156): the only place that
 * decides whether its offer price or its regular price applies.
 *
 * Every price a partner is shown, quoted or charged for buying a package is
 * read here, so the cards, the checkout, the mobile API and the payment cannot
 * disagree. Worked out from the clock each time: an offer starts and ends on
 * the second, with nothing to run first and nothing cached to go stale.
 *
 * An offer that takes nothing off, or everything, is ignored, whatever the row
 * says: a mistake in the data can then never raise a price or give a package
 * away.
 */
final readonly class PackagePrice
{
    private function __construct(
        /** What it costs with no offer. */
        public Money $regular,
        /** What it costs at this moment. */
        public Money $payable,
        /** When the offer in force ends; null when none is, or when it runs until ended. */
        public ?CarbonImmutable $endsAt,
    ) {}

    /**
     * @param  Money|null  $owed  what the offer comes off when that is not the whole
     *                            package: for a partner moving up, what is left to
     *                            pay after the credit for the package held
     */
    public static function of(Package $package, CouponPurchase $purchase, ?CarbonImmutable $at = null, ?Money $owed = null): self
    {
        $regular = $owed ?? $package->fee;
        $offer = self::statusOf($package, $at ?? CarbonImmutable::now()) === PackageOfferStatus::Active
            ? $package->discount($purchase)?->priceAfter($regular)
            : null;

        return new self(
            regular: $regular,
            payable: $offer ?? $regular,
            endsAt: $offer === null ? null : $package->offer_ends_at,
        );
    }

    /**
     * An offer runs from its start up to, and not including, its end.
     */
    public static function statusOf(Package $package, CarbonImmutable $at): ?PackageOfferStatus
    {
        return match (true) {
            $package->discount(CouponPurchase::Activation) === null && $package->discount(CouponPurchase::Upgrade) === null => null,
            ! $package->offer_enabled || $package->offer_starts_at === null => PackageOfferStatus::Disabled,
            $package->offer_ends_at !== null && $at->greaterThanOrEqualTo($package->offer_ends_at) => PackageOfferStatus::Expired,
            $at->lessThan($package->offer_starts_at) => PackageOfferStatus::Scheduled,
            default => PackageOfferStatus::Active,
        };
    }

    public function isOnOffer(): bool
    {
        return $this->payable->lessThan($this->regular);
    }

    /**
     * The whole percentage off, rounded down, so a badge never promises more
     * than is taken off.
     */
    public static function percentOff(Money $regular, Money $offer): int
    {
        if (! $regular->isPositive() || ! $offer->lessThan($regular)) {
            return 0;
        }

        $share = bcdiv($regular->minus($offer)->toDecimal(), $regular->toDecimal(), 12);

        return (int) bcmul($share, '100', 0);
    }

    /**
     * The offer as every screen and the mobile API show it, or null when the
     * regular price applies.
     *
     * @return array{price: array<string, mixed>, percent_off: int, ends_at: string|null, ends_label: string|null}|null
     */
    public function offer(): ?array
    {
        if (! $this->isOnOffer()) {
            return null;
        }

        return [
            'price' => $this->payable->jsonSerialize(),
            'percent_off' => self::percentOff($this->regular, $this->payable),
            'ends_at' => $this->endsAt?->toIso8601String(),
            'ends_label' => self::lastDay($this->endsAt),
        ];
    }

    /**
     * The last day an offer runs, for a buyer: a date and no time (owner,
     * 2026-12-31). One ending at midnight ran out with the day before.
     */
    public static function lastDay(?CarbonImmutable $endsAt): ?string
    {
        return $endsAt?->subSecond()->setTimezone((string) config('app.timezone'))->translatedFormat('j M Y');
    }
}
