<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Inventory\Queries\PartnerPurchaseOutcome;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Console\Command;

/**
 * `php artisan storefront-profit:own-stock-back-pay` — decision 3 of the My
 * Products plan (approved 2026-12-14): a report first, then a one-time credit
 * only after the owner approves it.
 *
 * A Storefront sale filled from the Partner's own units has been charged
 * nothing for them since profit formula 4: the Partner paid for them when they
 * bought them. Profits credited before that took their cost from the sale a
 * second time. This lists every such profit still credited, line by line, and
 * splits what each was charged by where its units came from:
 *
 *  - **owed**: units of a purchase kept at Banij (stored, or never shipped) --
 *    the Partner paid for them twice;
 *  - **not owed**: units of a purchase that was also delivered to the Partner
 *    -- Banij sent the storefront customer units of its own, so the charge
 *    was right;
 *  - **needs a decision**: units from opening stock, sold before cost lots
 *    existed, priced by finance, or from a purchase on the way or come back.
 *
 * A second section lists profits credited under formula 4 whose units came
 * from purchases delivered to the Partner: those were charged nothing, though
 * Banij supplied the units.
 *
 * Reads only: nothing is credited or changed.
 */
class StorefrontProfitOwnStockBackPayCommand extends Command
{
    protected $signature = 'storefront-profit:own-stock-back-pay';

    protected $description = 'List credited Storefront profits that were charged the cost of the Partner\'s own units, and what is owed back (reads only)';

    private const OWED = 'owed';

    private const NOT_OWED = 'not_owed';

    private const DECIDE = 'decide';

    public function handle(PartnerStockCostLots $lots, PartnerPurchaseOutcome $outcomes): int
    {
        $currency = Currency::base();
        $zero = Money::zero($currency);

        $old = [];
        $owedByBusiness = [];
        $sums = [self::OWED => $zero, self::NOT_OWED => $zero, self::DECIDE => $zero];
        $uncharged = [];
        $unchargedTotal = $zero;

        PartnerStorefrontProfit::query()
            ->where('status', StorefrontProfitStatus::Released->value)
            ->whereHas('lines.orderItem.stockReservation', fn ($reservation) => $reservation->whereNotNull('partner_stock_item_id'))
            ->with(['order:id,reference', 'businessAccount:id,name', 'lines.orderItem.stockReservation'])
            ->orderBy('id')
            ->chunkById(200, function ($profits) use ($lots, $outcomes, $zero, &$old, &$owedByBusiness, &$sums, &$uncharged, &$unchargedTotal) {
                foreach ($profits as $profit) {
                    /** @var PartnerStorefrontProfit $profit */
                    $split = [self::OWED => $zero, self::NOT_OWED => $zero, self::DECIDE => $zero];
                    $charged = $zero;
                    $units = 0;

                    foreach ($profit->lines as $line) {
                        if ($line->orderItem->stockReservation?->partner_stock_item_id === null || $line->cost_amount === null) {
                            continue;
                        }

                        $units += $line->quantity - $line->returned_quantity;
                        $charged = $charged->plus($line->cost_amount);

                        foreach ($this->split($line, $lots, $outcomes) as $bucket => $amount) {
                            $split[$bucket] = $split[$bucket]->plus($amount);
                        }
                    }

                    if (! $charged->isPositive()) {
                        continue;
                    }

                    $business = $profit->businessAccount->name ?? '—';
                    $credited = $profit->released_at?->toDateString() ?? '—';

                    if ($profit->formula_version < StorefrontProfitCalculator::CURRENT_FORMULA) {
                        $old[] = [
                            $profit->order->reference, $business, $credited, $profit->formula_version, $units,
                            $charged->format(), $split[self::OWED]->format(), $split[self::NOT_OWED]->format(), $split[self::DECIDE]->format(),
                        ];

                        foreach ($split as $bucket => $amount) {
                            $sums[$bucket] = $sums[$bucket]->plus($amount);
                        }

                        if ($split[self::OWED]->isPositive()) {
                            $owedByBusiness[$business] ??= ['orders' => 0, 'owed' => $zero];
                            $owedByBusiness[$business]['orders']++;
                            $owedByBusiness[$business]['owed'] = $owedByBusiness[$business]['owed']->plus($split[self::OWED]);
                        }

                        continue;
                    }

                    // Formula 4 charged nothing; the units of a delivered purchase
                    // were Banij's own, so their cost went uncharged.
                    if ($split[self::NOT_OWED]->isPositive()) {
                        $uncharged[] = [$profit->order->reference, $business, $credited, $split[self::NOT_OWED]->format()];
                        $unchargedTotal = $unchargedTotal->plus($split[self::NOT_OWED]);
                    }
                }
            });

        if ($old === []) {
            $this->components->info('No credited Storefront profit was charged the cost of the Partner\'s own units.');
        } else {
            $this->table(['Order', 'Business', 'Credited on', 'Formula', 'Own units kept', 'Cost charged', 'Owed back', 'Not owed', 'Needs a decision'], $old);

            if ($owedByBusiness !== []) {
                ksort($owedByBusiness);
                $this->table(['Business', 'Orders', 'Owed back'], array_map(
                    fn (string $business, array $row) => [$business, $row['orders'], $row['owed']->format()],
                    array_keys($owedByBusiness),
                    $owedByBusiness,
                ));
            }

            $this->line(sprintf(
                'Owed back: %s to %d business(es). Not owed: %s. Needs a decision: %s.',
                $sums[self::OWED]->format(), count($owedByBusiness), $sums[self::NOT_OWED]->format(), $sums[self::DECIDE]->format(),
            ));
        }

        if ($uncharged !== []) {
            $this->table(['Order', 'Business', 'Credited on', 'Cost not charged'], $uncharged);
            $this->components->warn('Credited since the new formula from units of purchases delivered to the Partner, so charged nothing: '.$unchargedTotal->format().'.');
        }

        $this->components->info('Nothing was credited or changed.');

        return self::SUCCESS;
    }

    /**
     * What one line was charged for its kept units, split by where they came
     * from: each lot the sale took from, the newest giving back the returns
     * first -- exactly as the charge was worked out.
     *
     * @return array<string, Money>
     */
    protected function split(PartnerStorefrontProfitLine $line, PartnerStockCostLots $lots, PartnerPurchaseOutcome $outcomes): array
    {
        $charged = $line->cost_amount ?? Money::zero(Currency::from($line->currency_code));
        $reservationId = $line->orderItem->stock_reservation_id;

        if ($line->cost_basis !== 'fifo_lots' || $reservationId === null) {
            return [self::DECIDE => $charged];
        }

        $split = [];
        $toGiveBack = max(0, $line->returned_quantity);
        $sum = Money::zero($charged->currency);

        foreach ($lots->allocationsFor($reservationId)->reverse() as $allocation) {
            $back = min($toGiveBack, $allocation['quantity']);
            $toGiveBack -= $back;
            $kept = $allocation['quantity'] - $back;

            if ($kept === 0) {
                continue;
            }

            if ($allocation['cost'] === null) {
                return [self::DECIDE => $charged];
            }

            /** @var PartnerStockCostLot $lot */
            $lot = $allocation['lot'];
            $outcome = $outcomes->forLot($lot);
            $bucket = match (true) {
                PartnerPurchaseOutcome::isAtBanij($outcome) => self::OWED,
                $outcome === PartnerPurchaseOutcome::DELIVERED => self::NOT_OWED,
                default => self::DECIDE,
            };

            $cost = $lots->share($allocation['cost'], $allocation['quantity'], 0, $kept);
            $split[$bucket] = ($split[$bucket] ?? Money::zero($charged->currency))->plus($cost);
            $sum = $sum->plus($cost);
        }

        // The lots must account for exactly what was charged; if they do not,
        // a person decides rather than the report guessing.
        if (! $sum->equals($charged)) {
            return [self::DECIDE => $charged];
        }

        return $split;
    }
}
