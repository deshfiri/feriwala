<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Billing\CouponBudget;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Package\Models\UserPackage;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What Banij's coupons did over a period (D124): one module at a time,
 * read from the uses themselves.
 *
 * The period is when a use was **used** (its money arrived); a use given back
 * after a refund counts in the period it was given back. Money is kept apart
 * so nothing is counted twice:
 *
 *   - **gross** — what the goods or fees came to before the coupon, a package's
 *     offer and the credit for the one held already taken off (D156);
 *   - **discount** — what coupons took off (and, for wholesale, off delivery);
 *   - **net** — gross less every discount on those payments;
 *   - **collected** — what the payments brought in, tax and deposits included;
 *   - **refunded** — what was paid back on those payments.
 *
 * Package payments are always paid in full, so nothing is outstanding.
 * Wholesale profit is worked out at each line's cost (the supplier's rate on
 * the line, or the product's base cost today); lines without one are left
 * out of it and counted. Profit is for staff who may see costs only.
 */
class CouponReport
{
    public function __construct(protected CouponBudget $budgets) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(CouponModule $module, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $withProfit): array
    {
        $tz = (string) config('app.timezone');
        $from = $from?->setTimezone($tz)->startOfDay();
        $to = $to?->setTimezone($tz)->endOfDay();

        $used = fn () => DB::table('coupon_redemptions as r')
            ->join('coupons as c', 'c.id', '=', 'r.coupon_id')
            ->where('c.module', $module->value)
            ->whereIn('r.status', [RedemptionStatus::Redeemed->value, RedemptionStatus::Returned->value])
            ->when($from !== null, fn (Builder $q) => $q->where('r.redeemed_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('r.redeemed_at', '<=', $to));

        $returned = DB::table('coupon_redemptions as r')
            ->join('coupons as c', 'c.id', '=', 'r.coupon_id')
            ->where('c.module', $module->value)
            ->where('r.status', RedemptionStatus::Returned->value)
            ->when($from !== null, fn (Builder $q) => $q->where('r.returned_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('r.returned_at', '<=', $to))
            ->selectRaw('count(*) as uses, coalesce(sum(r.amount), 0) as amount')
            ->first();

        $payments = array_values(array_map(fn ($id) => (int) $id, $used()->whereNotNull('r.payment_id')->pluck('r.payment_id')->all()));
        $totals = $used()->selectRaw('count(*) as uses, coalesce(sum(r.amount), 0) as amount')->first();

        $common = [
            'uses' => (int) ($totals->uses ?? 0),
            'discount' => $this->money($totals->amount ?? 0),
            'returned_uses' => (int) ($returned->uses ?? 0),
            'returned' => $this->money($returned->amount ?? 0),
            'collected' => $this->money(DB::table('payments')->whereIn('id', $payments)->sum('amount')),
            'refunded' => $this->money(DB::table('refund_requests')->whereIn('payment_id', $payments)->where('status', 'processed')->sum('amount')),
            ...$this->budgetFigures($module),
        ];

        return [
            'common' => $common,
            'coupons' => $this->byCoupon($module, $used),
            'partners' => $this->byPartner($used),
            ...($module === CouponModule::Package
                ? $this->package($payments, $used)
                : $this->wholesale($payments, $withProfit)),
        ];
    }

    /**
     * Budgets of the module's coupons that have one: set, used, held, left.
     *
     * @return array{budget: Money, budget_used: Money, budget_held: Money, budget_left: Money}
     */
    protected function budgetFigures(CouponModule $module): array
    {
        $budget = $this->money(0);
        $used = $this->money(0);
        $held = $this->money(0);

        Coupon::query()->inModule($module)->whereNotNull('budget_total')->each(function (Coupon $coupon) use (&$budget, &$used, &$held) {
            $figures = $this->budgets->figures($coupon);
            $budget = $budget->plus($coupon->budget_total ?? $this->money(0));
            $used = $used->plus($figures['used']);
            $held = $held->plus($figures['held']);
        });

        $left = $budget->minus($used)->minus($held);

        return [
            'budget' => $budget,
            'budget_used' => $used,
            'budget_held' => $held,
            'budget_left' => $left->isNegative() ? $this->money(0) : $left,
        ];
    }

    /**
     * Each coupon used in the period: uses, discount, held now, given back.
     *
     * @param  callable(): Builder  $used
     * @return list<array<string, mixed>>
     */
    protected function byCoupon(CouponModule $module, callable $used): array
    {
        $rows = $used()
            ->groupBy('c.id', 'c.public_id', 'c.code', 'c.name', 'c.budget_total')
            ->selectRaw("c.id, c.public_id, c.code, c.name, c.budget_total, count(*) as uses, coalesce(sum(r.amount), 0) as amount, sum(case when r.status = 'returned' then 1 else 0 end) as returned")
            ->orderByDesc('amount')
            ->limit(500)
            ->get();

        $held = DB::table('coupon_redemptions')
            ->whereIn('coupon_id', $rows->pluck('id')->all())
            ->where('status', RedemptionStatus::Reserved->value)
            ->groupBy('coupon_id')
            ->selectRaw('coupon_id, coalesce(sum(amount), 0) as amount')
            ->pluck('amount', 'coupon_id');

        return array_values($rows->map(fn ($row) => [
            'id' => (string) $row->public_id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'uses' => (int) $row->uses,
            'returned' => (int) $row->returned,
            'discount' => $this->money($row->amount),
            'held' => $this->money($held[$row->id] ?? 0),
            'budget' => $row->budget_total === null ? null : $this->money($row->budget_total),
        ])->all());
    }

    /**
     * The partners who used most, by discount.
     *
     * @param  callable(): Builder  $used
     * @return list<array<string, mixed>>
     */
    protected function byPartner(callable $used): array
    {
        return array_values($used()
            ->join('business_accounts as a', 'a.id', '=', 'r.business_account_id')
            ->groupBy('a.id', 'a.name', 'a.partner_number')
            ->selectRaw('a.name, a.partner_number, count(*) as uses, coalesce(sum(r.amount), 0) as amount')
            ->orderByDesc('amount')
            ->limit(50)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'partner_number' => $row->partner_number,
                'uses' => (int) $row->uses,
                'discount' => $this->money($row->amount),
            ])->all());
    }

    /**
     * Package payments that used a coupon.
     *
     * @param  list<int>  $payments
     * @param  callable(): Builder  $used
     * @return array<string, mixed>
     */
    protected function package(array $payments, callable $used): array
    {
        $fees = [AllocationType::RegistrationFee->value, AllocationType::PackageFee->value, AllocationType::RenewalFee->value];

        $charged = $this->money(DB::table('payment_allocations')->whereIn('payment_id', $payments)->whereIn('type', $fees)->sum('amount'));
        $discounts = $this->money(DB::table('payment_allocations')->whereIn('payment_id', $payments)->where('type', AllocationType::Discount->value)->sum('amount'));
        $net = $charged->minus($discounts);
        $coupons = $this->money($used()->whereNotNull('r.payment_id')->sum('r.amount'));

        $byPackage = DB::table('payments as p')
            ->join('user_packages as up', fn ($join) => $join->on('up.id', '=', 'p.payable_id')->where('p.payable_type', (new UserPackage)->getMorphClass()))
            ->join('packages as pk', 'pk.id', '=', 'up.package_id')
            ->join('coupon_redemptions as r', 'r.payment_id', '=', 'p.id')
            ->whereIn('p.id', $payments)
            ->groupBy('pk.id', 'pk.name')
            ->selectRaw('pk.name, count(*) as uses, coalesce(sum(r.amount), 0) as amount')
            ->orderByDesc('amount')
            ->get();

        // Which payment it was: the purpose, and a renewal after the term ran out from the hold's own record.
        $byKind = [];

        foreach ($used()->leftJoin('payments as p', 'p.id', '=', 'r.payment_id')->get(['p.purpose', 'r.amount', 'r.snapshot']) as $row) {
            $snapshot = is_string($row->snapshot) ? json_decode($row->snapshot, true) : null;
            $kind = is_array($snapshot) && isset($snapshot['protection']['purchase'])
                ? (string) $snapshot['protection']['purchase']
                : match ($row->purpose) {
                    PaymentPurpose::PackageRenewal->value => 'renewal',
                    PaymentPurpose::PackageUpgrade->value => 'upgrade',
                    default => 'activation',
                };

            $byKind[$kind] ??= ['kind' => $kind, 'uses' => 0, 'discount' => $this->money(0)];
            $byKind[$kind]['uses']++;
            $byKind[$kind]['discount'] = $byKind[$kind]['discount']->plus($this->money($row->amount));
        }

        return [
            'package' => [
                'purchases' => count($payments),
                'gross' => $net->plus($coupons),
                'net' => $net,
            ],
            'packages' => array_values($byPackage->map(fn ($row) => ['name' => (string) $row->name, 'uses' => (int) $row->uses, 'discount' => $this->money($row->amount)])->all()),
            'kinds' => array_values($byKind),
        ];
    }

    /**
     * Wholesale orders that used a coupon.
     *
     * @param  list<int>  $payments
     * @return array<string, mixed>
     */
    protected function wholesale(array $payments, bool $withProfit): array
    {
        $orders = DB::table('orders')->whereIn('payment_id', $payments);
        $sums = (clone $orders)->selectRaw('count(*) as orders, coalesce(sum(subtotal), 0) as subtotal, coalesce(sum(discount), 0) as discount, coalesce(sum(delivery), 0) as delivery, coalesce(sum(delivery_discount), 0) as delivery_discount')->first();
        $orderIds = (clone $orders)->pluck('id')->all();

        $items = DB::table('order_items as i')
            ->join('products as pr', 'pr.id', '=', 'i.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.product_variant_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'pr.category_id')
            ->whereIn('i.order_id', $orderIds)
            ->get(['pr.name as product', 'cat.name as category', 'i.quantity', 'i.line_subtotal', 'i.discount', 'i.supplier_rate', 'pr.base_cost', 'v.base_cost as variant_cost']);

        $products = [];
        $categories = [];
        $before = $this->money(0);
        $costed = 0;

        foreach ($items as $item) {
            $discount = $this->money($item->discount ?? 0);
            $products[$item->product] ??= ['name' => (string) $item->product, 'quantity' => 0, 'discount' => $this->money(0)];
            $products[$item->product]['quantity'] += (int) $item->quantity;
            $products[$item->product]['discount'] = $products[$item->product]['discount']->plus($discount);

            $category = (string) ($item->category ?? '');
            $categories[$category] ??= ['name' => $category, 'quantity' => 0, 'discount' => $this->money(0)];
            $categories[$category]['quantity'] += (int) $item->quantity;
            $categories[$category]['discount'] = $categories[$category]['discount']->plus($discount);

            $cost = $this->unitCost($item);

            if ($cost !== null) {
                $before = $before->plus($this->money($item->line_subtotal)->minus($cost->multipliedBy((int) $item->quantity)));
                $costed++;
            }
        }

        $productDiscount = $this->money($sums->discount ?? 0);
        $deliveryDiscount = $this->money($sums->delivery_discount ?? 0);
        $sort = fn (array $rows) => array_values(collect($rows)->sortByDesc(fn (array $row) => $row['discount']->toDecimal())->take(50)->all());

        return [
            'wholesale' => [
                'orders' => (int) ($sums->orders ?? 0),
                'gross' => $this->money($sums->subtotal ?? 0),
                'product_discount' => $productDiscount,
                'delivery' => $this->money($sums->delivery ?? 0)->plus($deliveryDiscount),
                'delivery_discount' => $deliveryDiscount,
                'net' => $this->money($sums->subtotal ?? 0)->minus($productDiscount)->plus($this->money($sums->delivery ?? 0)),
            ],
            'profit' => $withProfit ? [
                'before' => $before,
                'after' => $before->minus($productDiscount)->minus($deliveryDiscount),
                'lines_costed' => $costed,
                'lines' => $items->count(),
            ] : null,
            'products' => $sort($products),
            'categories' => $sort($categories),
        ];
    }

    /** A line's unit cost: the supplier's rate, else the product's base cost today. */
    protected function unitCost(object $item): ?Money
    {
        foreach ([$item->supplier_rate ?? null, $item->variant_cost ?? null, $item->base_cost ?? null] as $value) {
            if ($value !== null && $this->money($value)->isPositive()) {
                return $this->money($value);
            }
        }

        return null;
    }

    protected function money(mixed $amount): Money
    {
        return Money::fromDecimal((string) ($amount ?? '0'));
    }
}
