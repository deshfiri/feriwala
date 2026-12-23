<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Exceptions\CouponRefused;
use App\Domain\Billing\Models\Coupon;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * Banij's own coupons for the package payment, issued from the admin panel
 * (Project Owner, 2026-12-23; D118, amending D44 for package fees only).
 *
 * A coupon is made, changed and switched on or off; never deleted, because a
 * payment that used one names it. Every change is audited as sensitive:
 * revenue given away is what a reconciliation goes looking for.
 */
class ManageCoupons
{
    /** 100%, in basis points. */
    public const MAXIMUM_BASIS_POINTS = 10000;

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function create(User $actor, CouponDetails $details): Coupon
    {
        $this->guard($details);

        if (Coupon::query()->withCode($details->code)->exists()) {
            throw new CouponRefused('code', __('billing.package_coupons.refused.duplicate'));
        }

        return $this->database->transaction(function () use ($actor, $details) {
            $coupon = Coupon::create([
                ...$details->attributes(),
                'redeemed_count' => 0,
                'created_by' => $actor->id,
            ]);

            $this->log('billing.coupon_created', $actor, $coupon, null, $details->auditable());

            return $coupon;
        });
    }

    public function update(User $actor, Coupon $coupon, CouponDetails $details): Coupon
    {
        $this->guard($details);

        $taken = Coupon::query()->withCode($details->code)->whereKeyNot($coupon->id)->exists();

        if ($taken) {
            throw new CouponRefused('code', __('billing.package_coupons.refused.duplicate'));
        }

        return $this->database->transaction(function () use ($actor, $coupon, $details) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            // A total use limit below what was already used would refuse
            // nothing and read as a mistake.
            if ($details->usageLimit !== null && $details->usageLimit < $locked->redeemed_count) {
                throw new CouponRefused('usage_limit', __('billing.package_coupons.refused.limit_below_used', ['used' => $locked->redeemed_count]));
            }

            $before = CouponDetails::fromCoupon($locked)->auditable();
            $locked->forceFill($details->attributes())->save();

            $this->log('billing.coupon_updated', $actor, $locked, $before, $details->auditable());

            return $locked;
        });
    }

    /** Switch a coupon on or off. Off refuses the code from now on. */
    public function setActive(User $actor, Coupon $coupon, bool $active): Coupon
    {
        return $this->database->transaction(function () use ($actor, $coupon, $active) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            if ($locked->is_active === $active) {
                return $locked;
            }

            $locked->forceFill(['is_active' => $active])->save();

            $this->log($active ? 'billing.coupon_switched_on' : 'billing.coupon_withdrawn', $actor, $locked, ['is_active' => ! $active], ['is_active' => $active]);

            return $locked;
        });
    }

    /**
     * @throws CouponRefused
     */
    protected function guard(CouponDetails $details): void
    {
        if ($details->code === '') {
            throw new CouponRefused('code', __('billing.package_coupons.refused.code'));
        }

        if ($details->type === DiscountType::Percentage
            && ($details->basisPoints <= 0 || $details->basisPoints > self::MAXIMUM_BASIS_POINTS)) {
            throw new CouponRefused('value', __('billing.package_coupons.refused.percent'));
        }

        if ($details->type === DiscountType::Fixed && ($details->amount === null || ! $details->amount->isPositive())) {
            throw new CouponRefused('value', __('billing.package_coupons.refused.amount'));
        }

        if ($details->effectiveUntil !== null && ! $details->effectiveUntil->isAfter($details->effectiveFrom)) {
            throw new CouponRefused('expires_at', __('billing.package_coupons.refused.dates'));
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    protected function log(string $action, User $actor, Coupon $coupon, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Coupon::class,
            auditableId: $coupon->id,
            before: $before,
            after: $after,
            module: 'payment',
            isSensitive: true,
        ));
    }
}
