<?php

namespace App\Domain\Wholesale;

use App\Domain\Billing\CouponBudget;
use App\Domain\Billing\CouponHistory;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\CouponVersion;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * A wholesale order's coupon, worked out again when its lines change (D124).
 *
 * Under the coupon's terms as they were when the order was placed (its saved
 * version), never today's: the products and categories it is for, the least
 * spend and pieces, the rate or amount and its cap, and whether a discount
 * over what the products can carry is lowered or dropped. Each line is held
 * to its own profit again, at today's costs. The order keeps its one use of
 * the coupon: nothing new is held. Only more discount than the order had is
 * checked against the budgets, and then only the extra.
 *
 * A delivery coupon is left as it was: delivery on a changed order is staff's
 * to set.
 */
class WholesaleCouponRevaluation
{
    public function __construct(
        protected CouponValidator $coupons,
        protected WholesaleProfitProtection $protection,
        protected CouponBudget $budgets,
        protected CouponHistory $history,
    ) {}

    /** The coupon use the order was paid with, while it still counts. */
    public function redemptionFor(Order $order): ?CouponRedemption
    {
        if ($order->payment_id === null) {
            return null;
        }

        return CouponRedemption::query()
            ->where('payment_id', $order->payment_id)
            ->whereIn('status', array_map(fn (RedemptionStatus $status) => $status->value, RedemptionStatus::counting()))
            ->with('coupon')
            ->first();
    }

    /**
     * The order's coupon discount on these lines, and each line's share, by
     * the key given; null when the order has no product coupon to work out.
     *
     * @param  list<WholesaleLine>  $lines
     * @return array{total: Money, shares: array<string, Money>}|null
     */
    public function revalue(Order $order, array $lines): ?array
    {
        $redemption = $this->redemptionFor($order);
        $coupon = $redemption?->coupon;

        if ($redemption === null || $coupon === null || $coupon->applies_to !== CouponScope::WholesaleOrder) {
            return null;
        }

        $currency = Currency::from($order->currency_code);
        $zero = Money::zero($currency);
        $terms = CouponVersion::query()
            ->where('coupon_id', $coupon->id)
            ->where('version', $redemption->coupon_version ?? $coupon->version)
            ->value('terms');
        $terms = is_string($terms) ? json_decode($terms, true) : $terms;
        $terms = is_array($terms) ? $terms : [];

        $products = $this->rules($terms, 'products', fn () => $coupon->productRules()->pluck('rule', 'product_id')->all(), CouponProduct::INCLUDE, CouponProduct::EXCLUDE);
        $categories = $this->rules($terms, 'categories', fn () => $coupon->categoryRules()->pluck('rule', 'category_id')->all(), CouponCategory::INCLUDE, CouponCategory::EXCLUDE);
        $then = $this->asItWas($coupon, $terms, $currency);

        $eligible = array_values(array_filter($lines, fn (WholesaleLine $line) => $this->coupons->lineAllowedBy($products, $categories, $line)));
        $none = ['total' => $zero, 'shares' => []];

        $spend = array_reduce($eligible, fn (Money $sum, WholesaleLine $line) => $sum->plus($line->lineTotal), $zero);
        $pieces = array_sum(array_map(fn (WholesaleLine $line) => $line->quantity, $eligible));

        if ($eligible === []
            || ($then->minimum_spend !== null && $then->minimum_spend->isPositive() && $spend->lessThan($then->minimum_spend))
            || ($then->minimum_quantity !== null && $pieces < $then->minimum_quantity)) {
            return $none;
        }

        $rooms = [];
        $weights = [];

        foreach ($eligible as $line) {
            $rooms[$line->key] = $this->protection->room($line);
            $weights[$line->key] = $line->lineTotal;
        }

        $capacity = array_reduce($rooms, fn (Money $sum, Money $room) => $sum->plus($room), $zero);
        $base = array_reduce(
            array_filter($eligible, fn (WholesaleLine $line) => $rooms[$line->key]->isPositive()),
            fn (Money $sum, WholesaleLine $line) => $sum->plus($line->lineTotal),
            $zero,
        );

        if (! $base->isPositive()) {
            return $none;
        }

        $allowed = $then->discountOn($base);

        if ($allowed->greaterThan($capacity)) {
            if ($then->over_limit === CouponOverLimit::Refuse) {
                return $none;
            }

            $allowed = $capacity;
        }

        // More than the order had: only the extra is held to the budgets.
        if ($allowed->greaterThan($redemption->amount)) {
            $room = $this->budgets->room($coupon, $redemption->business_account_id);

            if ($room !== null && $allowed->minus($redemption->amount)->greaterThan($room)) {
                $allowed = $redemption->amount->plus($room);
            }
        }

        $shares = WholesaleDiscountAllocation::share($allowed, $weights, $rooms, $currency);
        $total = array_reduce($shares, fn (Money $sum, Money $share) => $sum->plus($share), $zero);

        return ['total' => $total, 'shares' => $shares];
    }

    /**
     * Keep the order's coupon use at its new amount, once the change is made.
     * Its use is not given back nor taken again; only what it is worth moves.
     */
    public function record(Order $order, Money $total, ?User $actor): void
    {
        $redemption = $this->redemptionFor($order);

        if ($redemption === null) {
            return;
        }

        $locked = CouponRedemption::query()->lockForUpdate()->find($redemption->id);

        if ($locked === null || $locked->amount->equals($total)) {
            return;
        }

        $before = $locked->amount;
        $locked->forceFill(['amount' => $total])->save();

        $this->history->record($locked->coupon_id, CouponEvent::ADJUSTED, actorId: $actor?->id, redemption: $locked, amount: $total, details: [
            'order' => $order->reference,
            'before' => $before->toDecimal(),
            'after' => $total->toDecimal(),
        ]);
    }

    /**
     * The coupon with the money terms of its saved version.
     *
     * @param  array<string, mixed>  $terms
     */
    protected function asItWas(Coupon $coupon, array $terms, Currency $currency): Coupon
    {
        $then = $coupon->replicate();

        if ($terms === []) {
            return $then;
        }

        $percent = ($terms['discount_type'] ?? null) === DiscountType::Percentage->value;
        $money = fn (mixed $value) => $value === null ? null : Money::fromDecimal((string) $value, $currency);

        $then->forceFill([
            'discount_type' => $percent ? DiscountType::Percentage : DiscountType::Fixed,
            'value' => $percent ? $this->basisPoints((string) ($terms['percent'] ?? '0')) : 0,
            'amount' => $percent ? null : $money($terms['amount'] ?? null),
            'minimum_spend' => $money($terms['minimum_spend'] ?? null),
            'maximum_discount' => $money($terms['maximum_discount'] ?? null),
            'minimum_quantity' => isset($terms['minimum_quantity']) ? (int) $terms['minimum_quantity'] : null,
            'over_limit' => CouponOverLimit::tryFrom((string) ($terms['over_limit'] ?? '')) ?? $coupon->over_limit,
        ]);

        return $then;
    }

    /**
     * A list's rules from the saved version, or the coupon's own when the
     * version is from before lists were kept.
     *
     * @param  array<string, mixed>  $terms
     * @param  callable(): array<int, string>  $current
     * @return array<int, string>
     */
    protected function rules(array $terms, string $name, callable $current, string $include, string $exclude): array
    {
        if (! array_key_exists('included_'.$name, $terms)) {
            return $current();
        }

        $rules = [];

        foreach ((array) $terms['included_'.$name] as $id) {
            $rules[(int) $id] = $include;
        }

        foreach ((array) ($terms['excluded_'.$name] ?? []) as $id) {
            $rules[(int) $id] = $exclude;
        }

        return $rules;
    }

    protected function basisPoints(string $percent): int
    {
        [$whole, $fraction] = array_pad(explode('.', $percent, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
