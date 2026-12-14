<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use Illuminate\Console\Command;

/**
 * `php artisan partner-stock:cancelled-purchases` — the paid wholesale purchases
 * that were cancelled and refunded but whose units were never taken back from
 * the Partner's own stock (the gap closed on 2026-12-14). Reads only: it lists
 * each line, how many units it gave, how many are still unused and how many
 * the Partner has already put to use, so the owner can decide what to do with
 * them. Nothing is changed.
 */
class PartnerStockCancelledPurchasesCommand extends Command
{
    protected $signature = 'partner-stock:cancelled-purchases';

    protected $description = 'List cancelled wholesale purchases whose units are still in the Partner\'s own stock (reads only)';

    public function handle(ReversePartnerPurchase $purchases): int
    {
        $rows = [];

        Order::query()
            ->where('source', OrderSource::ErpWholesale->value)
            ->whereNotNull('paid_at')
            ->whereNotNull('cancelled_at')
            ->with('businessAccount:id,name')
            ->orderBy('cancelled_at')
            ->chunkById(200, function ($orders) use ($purchases, &$rows) {
                foreach ($orders as $order) {
                    foreach ($purchases->lines($order) as $line) {
                        if ($line['reversed']) {
                            continue;
                        }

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
        $this->components->warn(count($rows).' line(s) still in Partner stock. Nothing was changed.');

        return self::SUCCESS;
    }
}
