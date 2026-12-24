<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponRedemption;
use App\Support\Money\Money;

/**
 * Writes what happened to a coupon into its history (D124). Only ever adds a
 * row; nothing here updates or deletes one.
 */
class CouponHistory
{
    /**
     * @param  array<string, mixed>|null  $details
     */
    public function record(
        Coupon|int $coupon,
        string $event,
        ?int $actorId = null,
        ?CouponRedemption $redemption = null,
        ?int $businessAccountId = null,
        ?Money $amount = null,
        ?array $details = null,
    ): CouponEvent {
        return CouponEvent::create([
            'coupon_id' => $coupon instanceof Coupon ? $coupon->id : $coupon,
            'coupon_redemption_id' => $redemption?->id,
            'business_account_id' => $businessAccountId ?? $redemption?->business_account_id,
            'event' => $event,
            'amount' => $amount,
            'currency_code' => $amount?->currency->value,
            'actor_id' => $actorId,
            'details' => $details,
            'created_at' => now(),
        ]);
    }
}
