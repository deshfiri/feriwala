<?php

namespace App\Domain\Billing;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Data\WholesalePurchase;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use Carbon\CarbonImmutable;

/**
 * The coupons a checkout can offer without a code being typed (D124).
 *
 * - **Automatic coupons:** of every open coupon set to apply itself, the one
 *   that takes most off this purchase, by the same checks as a typed code.
 *   Two that give the same: the higher priority, then the older.
 * - **Coupons staff gave this partner,** so the partner can see them and use
 *   one with a tap rather than having to be told its code.
 *
 * Reads only: nothing is held until the partner pays.
 */
class CouponFinder
{
    public function __construct(protected CouponValidator $coupons) {}

    public function bestForPackage(BusinessAccount $account, PackagePurchase $purchase, ?CarbonImmutable $at = null): ?CouponOutcome
    {
        if (! config('payment.package_coupons')) {
            return null;
        }

        $at ??= CarbonImmutable::now();
        $best = null;

        foreach ($this->automatic(CouponModule::Package, $at) as $coupon) {
            $outcome = $this->coupons->validateForPackage($coupon->code, $account, $purchase, $at);

            if (! $outcome->isAccepted || $outcome->discount === null || ! $outcome->discount->isPositive()) {
                continue;
            }

            if ($best === null || $outcome->discount->greaterThan($best->discount ?? $outcome->discount)) {
                $best = $outcome;
            }
        }

        return $best?->asAutomatic();
    }

    public function bestForWholesale(BusinessAccount $account, WholesalePurchase $purchase, ?CarbonImmutable $at = null): ?CouponOutcome
    {
        if (! config('payment.platform_coupons')) {
            return null;
        }

        $at ??= CarbonImmutable::now();
        $best = null;

        foreach ($this->automatic(CouponModule::Wholesale, $at) as $coupon) {
            $outcome = $this->coupons->wholesaleOutcome($coupon, $account, $purchase, $at, windowChecked: true);

            if (! $outcome->isAccepted || $outcome->discount === null || ! $outcome->discount->isPositive()) {
                continue;
            }

            if ($best === null || $outcome->discount->greaterThan($best->discount ?? $outcome->discount)) {
                $best = $outcome;
            }
        }

        return $best?->asAutomatic();
    }

    /**
     * The codes staff gave this partner that are still theirs to use, in one
     * module: live assignments of open coupons.
     *
     * @return list<array{code: string, name: string}>
     */
    public function givenTo(BusinessAccount $account, CouponModule $module, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();

        return array_values(CouponAssignment::query()
            ->where('business_account_id', $account->id)
            ->live($at)
            ->with('coupon')
            ->get()
            ->map(fn (CouponAssignment $given) => $given->coupon)
            ->filter(fn (?Coupon $coupon) => $coupon !== null && $coupon->module === $module && $coupon->isOpen($at))
            ->unique('id')
            ->map(fn (Coupon $coupon) => ['code' => $coupon->code, 'name' => $coupon->name])
            ->values()
            ->all());
    }

    /**
     * Open automatic coupons, the higher priority and then the older first, so
     * a tie on what they give goes to the one tried first.
     *
     * @return iterable<Coupon>
     */
    protected function automatic(CouponModule $module, CarbonImmutable $at): iterable
    {
        return Coupon::query()
            ->inModule($module)
            ->where('automatic', true)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->where('effective_from', '<=', $at)
            ->where(fn ($open) => $open->whereNull('effective_until')->orWhere('effective_until', '>', $at))
            ->orderByDesc('priority')
            ->orderBy('id')
            ->limit(50)
            ->get();
    }
}
