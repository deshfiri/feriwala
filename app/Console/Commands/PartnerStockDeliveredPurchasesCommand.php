<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Queries\PartnerPurchaseOutcome;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use Illuminate\Console\Command;

/**
 * `php artisan partner-stock:delivered-purchases` — decision 4 of the My
 * Products plan (approved 2026-12-14): a report first.
 *
 * Before the checkout asked "store or deliver", every paid wholesale purchase
 * gave the Partner units in their own stock **and** was shipped to them. This
 * lists every such purchase line still counted in a Partner's stock, by what
 * became of the purchase:
 *
 *  - **delivered** to the Partner: the units are with them, not at Banij, so
 *    the unused ones are to come out of their stock;
 *  - **never shipped**: kept, as stored at Banij Warehouse;
 *  - **partly delivered, on the way, or came back**: for the owner to decide.
 *
 * Reads only: nothing is changed until the owner approves what it found.
 */
class PartnerStockDeliveredPurchasesCommand extends Command
{
    protected $signature = 'partner-stock:delivered-purchases';

    protected $description = 'List purchases from before the store-or-deliver choice that are still in a Partner\'s own stock, and whether they were delivered to the Partner (reads only)';

    /** Fulfilment that has stopped: an order in any other state may still ship. */
    private const STOPPED = [OrderFulfillmentStatus::Fulfilled, OrderFulfillmentStatus::Cancelled, OrderFulfillmentStatus::OnHold];

    public function handle(ReversePartnerPurchase $purchases, PartnerPurchaseOutcome $outcomes): int
    {
        $rows = [];
        $totals = [];
        $stillShipping = [];

        Order::query()
            ->where('source', OrderSource::ErpWholesale->value)
            ->whereNotNull('paid_at')
            ->whereNull('cancelled_at')
            ->whereNull('wholesale_destination')
            ->with('businessAccount:id,name')
            ->orderBy('paid_at')
            ->chunkById(200, function ($orders) use ($purchases, $outcomes, &$rows, &$totals, &$stillShipping) {
                foreach ($orders as $order) {
                    /** @var Order $order */
                    $outcome = $outcomes->forOrder($order);

                    foreach ($purchases->lines($order) as $line) {
                        if ($line['reversed']) {
                            continue;
                        }

                        $used = $line['credited'] - $line['unused'];
                        $totals[$outcome] ??= ['lines' => 0, 'units' => 0, 'unused' => 0, 'used' => 0];
                        $totals[$outcome]['lines']++;
                        $totals[$outcome]['units'] += $line['credited'];
                        $totals[$outcome]['unused'] += $line['unused'];
                        $totals[$outcome]['used'] += $used;

                        // Kept as stored on the owner's decision: nothing will ship.
                        if ($outcome === PartnerPurchaseOutcome::NOT_SHIPPED && $order->status !== OrderStatus::Stored && ! in_array($order->fulfillment_status, self::STOPPED, true)) {
                            $stillShipping[$order->reference] = true;
                        }

                        $rows[] = [
                            $order->reference,
                            $order->businessAccount->name ?? '—',
                            $line['item']->sku,
                            $order->paid_at?->toDateString() ?? '—',
                            PartnerPurchaseOutcome::label($outcome),
                            $order->fulfillment_status->value,
                            $line['credited'],
                            $line['unused'],
                            $used,
                            $this->plan($outcome),
                        ];
                    }
                }
            });

        if ($rows === []) {
            $this->components->info('No purchase from before the store-or-deliver choice is still in a Partner\'s own stock.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Business', 'BPC', 'Paid on', 'What happened', 'Fulfilment', 'Units given', 'Still unused', 'Already used', 'Plan'], $rows);

        foreach ($totals as $outcome => $sum) {
            $this->line(sprintf(
                '%s: %d line(s), %d unit(s) given, %d still unused, %d already used.',
                PartnerPurchaseOutcome::label($outcome),
                $sum['lines'], $sum['units'], $sum['unused'], $sum['used'],
            ));
        }

        $delivered = $totals[PartnerPurchaseOutcome::DELIVERED]['unused'] ?? 0;

        if ($delivered > 0) {
            $this->components->warn("{$delivered} unused unit(s) of purchases delivered to the Partner are still counted as their stock at Banij. Until they are removed, a storefront sale of them is not charged their cost.");
        }

        if ($stillShipping !== []) {
            $this->components->warn('Never shipped but still in fulfilment, so they may yet ship: '.implode(', ', array_keys($stillShipping)));
        }

        $this->components->info(count($rows).' line(s) listed. Nothing was changed.');

        return self::SUCCESS;
    }

    protected function plan(string $outcome): string
    {
        return match ($outcome) {
            PartnerPurchaseOutcome::DELIVERED => 'Remove unused units',
            PartnerPurchaseOutcome::NOT_SHIPPED => 'Keep as stored',
            default => 'Needs a decision',
        };
    }
}
