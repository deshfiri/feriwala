<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/**
 * A Storefront profit as the Partner and staff read it: where it stands, how
 * much, and when it is credited. Figures come from the server only.
 */
class StorefrontProfitSummary
{
    /**
     * One order's profit, or null when it has none yet.
     *
     * @return array<string, mixed>|null the shape {@see present()} gives
     */
    public function forOrder(Order $order, bool $forStaff = false): ?array
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first();

        return $profit === null ? null : $this->present($profit, $order, $forStaff);
    }

    /**
     * One profit with its calculation, as the Partner reads it: the order, when
     * it was delivered, how it was paid, the product selling price, the product
     * cost, the delivery charge, the Platform fee, the profit, when it is
     * credited and when it was. The figures are the server's own, frozen
     * with the profit; nothing here works anything out.
     *
     * Partners read two settlement states by name: **Awaiting Payment** (the
     * 24-hour hold after delivery) and **Paid** (credited to their Banij
     * account); any other state keeps its own label and reason.
     *
     * @return array<string, mixed>
     */
    public function present(PartnerStorefrontProfit $profit, ?Order $order = null, bool $forStaff = false): array
    {
        $order ??= $profit->order;
        $breakdown = is_array($profit->breakdown) ? $profit->breakdown : [];
        $currency = $profit->currency_code;
        $money = static fn (mixed $decimal): ?array => is_string($decimal) || is_numeric($decimal)
            ? Money::fromDecimal((string) $decimal, Currency::from($currency))->jsonSerialize()
            : null;

        $settlement = match (true) {
            // A loss waiting out its hold is charged, not paid: its reason says so.
            $profit->status === StorefrontProfitStatus::Holding && $profit->profit_amount?->isNegative() !== true => 'awaiting_payment',
            $profit->status === StorefrontProfitStatus::Released => 'paid',
            default => null,
        };

        // Partly delivered and not counted yet (D74): the figures are still the whole
        // order's, so none of them is shown as if it were what the sale earned.
        $uncounted = $profit->status_reason === 'kept_not_recorded';

        // Under the Platform fee (D140); an order paid before it keeps the COD charge.
        $platformFeePercent = $breakdown['platform_fee_percent'] ?? null;
        $platformFee = $platformFeePercent === null ? null : Money::fromDecimal((string) $breakdown['platform_fee'], Currency::from($currency));
        $paymentMethod = $breakdown['payment_method'] ?? ($order->isCashOnDelivery() ? 'cod' : 'online');
        // Paid on delivery, its Platform fee may still change too: one paid online has its own.
        $help = $settlement === 'awaiting_payment' && $platformFeePercent !== null && $paymentMethod === 'cod' ? 'awaiting_payment_cod' : $settlement;

        return [
            'id' => $profit->public_id,
            'order' => ['id' => $order->public_id, 'reference' => $order->reference],
            'status' => $profit->status->value,
            'status_label' => $settlement !== null ? (string) __('storefront_profit.partner.settlement.'.$settlement) : $profit->status->label(),
            'status_tone' => $profit->status->tone(),
            'settlement' => $settlement,
            'description' => $help !== null ? (string) __('storefront_profit.partner.settlement.'.$help.'_help') : null,
            'reason' => $profit->status_reason === null ? null : $this->reason($profit->status_reason),
            'profit' => $uncounted ? null : $profit->profit_amount?->jsonSerialize(),
            'credited' => $profit->netCredited()->jsonSerialize(),
            'reversed' => $profit->reversed_amount->jsonSerialize(),
            'delivered_at' => $profit->delivered_at?->toIso8601String(),
            'release_at' => $uncounted ? null : $profit->release_at?->toIso8601String(),
            'released_at' => $profit->released_at?->toIso8601String(),
            // What the sale left owing, when it came to less than its wholesale price (D72).
            'payable' => $profit->payable === null ? null : [
                'id' => $profit->payable->public_id,
                'reference' => $profit->payable->reference,
                'status_label' => $profit->payable->status->label(),
                'status_tone' => $profit->payable->status->tone(),
                'remaining' => $profit->payable->remaining()->jsonSerialize(),
                // Staff who may not see wallets read the figures here, without the link.
                'url' => match (true) {
                    ! $forStaff => route('wallet.payables.show', $profit->payable->public_id),
                    Gate::allows('viewAny', PartnerPayable::class) => route('admin.partner-payables.show', $profit->payable->public_id),
                    default => null,
                },
            ],
            'reported_only' => $profit->status === StorefrontProfitStatus::ReportedOnly,
            'payment_method' => $paymentMethod,
            'breakdown' => $uncounted ? null : [
                'selling' => $money($breakdown['net_product_selling'] ?? null),
                'delivery' => $money($breakdown['delivery_charge'] ?? null),
                'customer_collection' => $money($breakdown['customer_collection'] ?? null),
                'cost' => $money($breakdown['calculated_wholesale_price_total'] ?? null),
                // Already paid for the Partner's own units: shown, never deducted (formula 4).
                'prepaid_cost' => $money($breakdown['prepaid_cost'] ?? '0'),
                // Null when there is none: the rate is 0%, or the order was paid before it.
                'platform_fee' => $platformFee?->isPositive() === true ? $platformFee->jsonSerialize() : null,
                'platform_fee_percent' => $platformFeePercent === null ? null : PlatformFeeRates::shown((string) $platformFeePercent),
                'platform_fee_products' => $platformFee?->isPositive() === true ? $money($breakdown['platform_fee_products'] ?? null) : null,
                // Nothing on an order under the Platform fee, which never has both.
                'cod_charge' => $money($breakdown['cod_charge'] ?? '0'),
                'cod_charge_percent' => (string) ($breakdown['cod_charge_percent'] ?? '0'),
                // The payment gateway fee, on an order paid online (D54).
                'gateway_fee' => $money($breakdown['gateway_fee'] ?? '0'),
                'gateway_fee_percent' => isset($breakdown['gateway_fee_percent']) ? PlatformFeeRates::shown((string) $breakdown['gateway_fee_percent']) : null,
                'gateway_fee_payer' => isset($breakdown['gateway_fee_payer']) ? (string) $breakdown['gateway_fee_payer'] : null,
                'formula_version' => $profit->formula_version,
            ],
        ];
    }

    /**
     * The Partner's own settlements, newest first: delivered orders only.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function listFor(BusinessAccount $account, int $perPage = 20): LengthAwarePaginator
    {
        $page = PartnerStorefrontProfit::query()
            ->with(['order', 'payable'])
            ->where('business_account_id', $account->id)
            ->whereNotNull('delivered_at')
            ->orderByDesc('delivered_at')
            ->orderByDesc('id')
            ->paginate($perPage, pageName: 'profits_page')
            ->withQueryString();

        return $page->through(fn (PartnerStorefrontProfit $profit) => $this->present($profit, $profit->order));
    }

    /**
     * What is on its way to the Partner's withdrawable balance: profits holding
     * or waiting on facts, with the soonest release time.
     *
     * @return array{amount: array<string, mixed>, count: int, next_release_at: string|null}
     */
    public function pendingFor(BusinessAccount $account, Currency $currency): array
    {
        $pending = PartnerStorefrontProfit::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', [StorefrontProfitStatus::Holding->value, StorefrontProfitStatus::AwaitingFacts->value, StorefrontProfitStatus::Blocked->value])
            // A sale at a loss is charged when its hold ends: no profit is on its way.
            ->where('profit_amount', '>', 0)
            ->get();

        $amount = $pending->reduce(
            fn (Money $sum, PartnerStorefrontProfit $profit) => $profit->profit_amount !== null
                ? $sum->plus($profit->profit_amount->minus($profit->legacy_credited_amount))
                : $sum,
            Money::zero($currency),
        );

        $next = $pending->where('status', StorefrontProfitStatus::Holding)->whereNotNull('release_at')->sortBy('release_at')->first();

        return [
            'amount' => $amount->jsonSerialize(),
            'count' => $pending->count(),
            'next_release_at' => $next?->release_at?->toIso8601String(),
        ];
    }

    protected function reason(string $code): string
    {
        $key = 'storefront_profit.reasons.'.$code;
        $line = __($key);

        return is_string($line) && $line !== $key ? $line : $code;
    }
}
