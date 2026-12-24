<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponRedemption;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * How much of a coupon's discount budgets is left (D124).
 *
 * Read from the uses themselves, never from a counter: what a coupon has given
 * is the sum of its held and used amounts, so a hold given back or a purchase
 * refunded frees its share by changing its own status, and the two cannot
 * drift. A budget left empty (null) is no budget at all, never ৳0.
 *
 * Read under the coupon's row lock when a use is held ({@see Actions\ReserveCoupon}),
 * so two checkouts cannot both spend the last of a budget.
 */
class CouponBudget
{
    /**
     * The most this coupon may still take off for this account, or null when
     * no budget limits it. Never negative.
     */
    public function room(Coupon $coupon, int $businessAccountId, ?CarbonImmutable $at = null): ?Money
    {
        $at ??= CarbonImmutable::now();
        $room = null;

        if ($coupon->budget_total !== null) {
            $room = $this->least($room, $coupon->budget_total->minus($this->committed($coupon)));
        }

        if ($coupon->budget_daily !== null) {
            $room = $this->least($room, $coupon->budget_daily->minus($this->committedOn($coupon, $at)));
        }

        if ($coupon->budget_per_partner !== null) {
            $room = $this->least($room, $coupon->budget_per_partner->minus($this->committedBy($coupon, $businessAccountId)));
        }

        if ($room === null) {
            return null;
        }

        return $room->isNegative() ? Money::zero($room->currency) : $room;
    }

    /** Held and used, all told. */
    public function committed(Coupon $coupon): Money
    {
        return $this->sum($coupon, CouponRedemption::query()->where('coupon_id', $coupon->id));
    }

    /** Held and used today, in Banij's own time zone. */
    public function committedOn(Coupon $coupon, CarbonImmutable $at): Money
    {
        $day = $at->setTimezone((string) config('app.timezone'));

        return $this->sum($coupon, CouponRedemption::query()
            ->where('coupon_id', $coupon->id)
            ->whereBetween('reserved_at', [$day->startOfDay(), $day->endOfDay()]));
    }

    /** Held and used by one account. */
    public function committedBy(Coupon $coupon, int $businessAccountId): Money
    {
        return $this->sum($coupon, CouponRedemption::query()
            ->where('coupon_id', $coupon->id)
            ->where('business_account_id', $businessAccountId));
    }

    /**
     * What the coupon has given (used) and is holding (unpaid checkouts).
     *
     * @return array{used: Money, held: Money, left: Money|null}
     */
    public function figures(Coupon $coupon): array
    {
        $used = $this->sum($coupon, CouponRedemption::query()->where('coupon_id', $coupon->id), [RedemptionStatus::Redeemed]);
        $held = $this->sum($coupon, CouponRedemption::query()->where('coupon_id', $coupon->id), [RedemptionStatus::Reserved]);
        $left = $coupon->budget_total?->minus($used)->minus($held);

        return [
            'used' => $used,
            'held' => $held,
            'left' => $left === null ? null : ($left->isNegative() ? Money::zero($left->currency) : $left),
        ];
    }

    /**
     * @param  Builder<CouponRedemption>  $query
     * @param  list<RedemptionStatus>|null  $statuses
     */
    protected function sum(Coupon $coupon, $query, ?array $statuses = null): Money
    {
        $total = $query
            ->whereIn('status', array_map(fn (RedemptionStatus $status) => $status->value, $statuses ?? RedemptionStatus::counting()))
            ->sum('amount');

        return Money::fromDecimal((string) $total, Currency::tryFrom($coupon->currency_code) ?? Currency::base());
    }

    protected function least(?Money $current, Money $candidate): Money
    {
        return $current === null || $candidate->lessThan($current) ? $candidate : $current;
    }
}
