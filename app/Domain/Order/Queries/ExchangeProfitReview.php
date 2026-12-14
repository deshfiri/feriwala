<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * Exchanges settled before the original sale stood (decided 2026-12-14,
 * Project Owner: "report first, then decide"). Until then an exchange counted
 * the swapped units as returned, so the original order's credited profit was
 * taken back although the customer kept a replacement.
 *
 * For every credited Storefront profit with something taken back, on an order
 * with an exchange, this works the profit out again under today's rule and
 * lists what was taken back beyond what still stands. **Read-only:** it writes
 * nothing, gives nothing back and posts nothing — Finance decides.
 */
class ExchangeProfitReview
{
    public function __construct(protected StorefrontProfitCalculator $calculator) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $exchanged = OrderReturn::query()
            ->where('case_type', ReturnCaseType::Exchange->value)
            ->select('order_id');

        $rows = [];

        PartnerStorefrontProfit::query()
            ->whereIn('order_id', $exchanged)
            ->whereHas('reversals')
            ->with(['order.items', 'businessAccount:id,name,partner_number', 'reversals'])
            ->orderBy('id')
            ->chunk(100, function ($profits) use (&$rows): void {
                foreach ($profits as $profit) {
                    $row = $this->row($profit);

                    if ($row !== null) {
                        $rows[] = $row;
                    }
                }
            });

        return $rows;
    }

    /**
     * @return array<string, mixed>|null null when nothing was taken back beyond what still stands
     */
    protected function row(PartnerStorefrontProfit $profit): ?array
    {
        $order = $profit->order;
        $currency = Currency::from($profit->currency_code);
        $zero = Money::zero($currency);

        $totals = $this->calculator->totals($order, $this->calculator->lines($order));
        $standsNow = $totals['profit'] === null ? null : $totals['profit']->minus($profit->legacy_credited_amount);

        if ($standsNow !== null && $standsNow->isNegative()) {
            $standsNow = $zero;
        }

        $credited = $profit->creditedTotal();
        $takenBack = $profit->reversals->reduce(fn (Money $sum, PartnerStorefrontProfitReversal $reversal) => $sum->plus($reversal->amount), $zero);
        $kept = $credited->minus($takenBack);
        $giveBack = $standsNow?->minus($kept);

        if ($giveBack !== null && ! $giveBack->isPositive()) {
            return null;
        }

        return [
            'id' => $profit->public_id,
            'order' => ['reference' => $order->reference, 'id' => $order->public_id],
            'partner' => ['name' => $profit->businessAccount->name, 'number' => $profit->businessAccount->partner_number],
            'exchanges' => OrderReturn::query()
                ->where('order_id', $order->id)
                ->where('case_type', ReturnCaseType::Exchange->value)
                ->orderBy('id')
                ->pluck('exchange_number')
                ->filter()
                ->values()
                ->all(),
            'credited' => $credited->jsonSerialize(),
            'taken_back' => $takenBack->jsonSerialize(),
            'stands_now' => $standsNow?->jsonSerialize(),
            'give_back' => $giveBack?->jsonSerialize(),
        ];
    }
}
