<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use Illuminate\Console\Command;

/**
 * `php artisan partner-stock:cancelled-purchases` — the paid wholesale purchases
 * that were cancelled and refunded but whose units were never taken back from
 * the Partner's own stock (the gap closed on 2026-12-14). It lists each line,
 * how many units it gave, how many are still unused and how many the Partner
 * has already put to use. Without `--apply` it reads only.
 *
 * `--apply` (approved by the Project Owner on 2026-12-14 for the purchases the
 * report found) takes back every purchase whose units are all still unused,
 * one order at a time and all or nothing, through {@see ReversePartnerPurchase}
 * — the same take-back a cancel now does, under its keys, so a repeat moves
 * nothing. A purchase with units already used is left as it is and listed.
 */
class PartnerStockCancelledPurchasesCommand extends Command
{
    protected $signature = 'partner-stock:cancelled-purchases {--apply : Take back the units of every listed purchase whose units are all unused}';

    protected $description = 'List cancelled wholesale purchases whose units are still in the Partner\'s own stock; --apply takes the unused ones back';

    public function handle(ReversePartnerPurchase $purchases): int
    {
        $rows = [];
        $pending = [];

        Order::query()
            ->where('source', OrderSource::ErpWholesale->value)
            ->whereNotNull('paid_at')
            ->whereNotNull('cancelled_at')
            ->with('businessAccount:id,name')
            ->orderBy('cancelled_at')
            ->chunkById(200, function ($orders) use ($purchases, &$rows, &$pending) {
                foreach ($orders as $order) {
                    foreach ($purchases->lines($order) as $line) {
                        if ($line['reversed']) {
                            continue;
                        }

                        $pending[$order->id] = $order;

                        $rows[] = [
                            $order->reference,
                            $order->businessAccount->name ?? '—',
                            $line['item']->sku,
                            $line['credited'],
                            $line['unused'],
                            $line['credited'] - $line['unused'],
                            $order->cancelled_at?->toDateTimeString() ?? '—',
                        ];
                    }
                }
            });

        if ($rows === []) {
            $this->components->info('No cancelled wholesale purchase still has units in a Partner\'s own stock.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Business', 'BPC', 'Units given', 'Still unused', 'Already used', 'Cancelled at'], $rows);

        if (! $this->option('apply')) {
            $this->components->warn(count($rows).' line(s) still in Partner stock. Nothing was changed.');

            return self::SUCCESS;
        }

        $taken = 0;
        $left = [];

        foreach ($pending as $order) {
            try {
                $taken += $purchases->handle($order, null, $order->reference.': cancelled and refunded; units taken back from the Partner\'s stock (repair approved 2026-12-14).');
            } catch (InventoryRefused) {
                $left[] = $order->reference;
            }
        }

        $this->components->info("Took back {$taken} unit(s) from ".(count($pending) - count($left)).' order(s).');

        if ($left !== []) {
            $this->components->warn('Left as they are, some units already used: '.implode(', ', $left));
        }

        return self::SUCCESS;
    }
}
