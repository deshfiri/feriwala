<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Order\Actions\KeepLegacyPurchaseStored;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use Illuminate\Console\Command;

/**
 * `php artisan partner-stock:keep-as-stored {order}` — keep one purchase from
 * before the store-or-deliver choice at Banij Warehouse as the Partner's own
 * stock, instead of shipping it ({@see KeepLegacyPurchaseStored}).
 *
 * Without `--apply` it reads only: it says whether the order can be kept and
 * what would change. `--apply` does it, once; a repeat changes nothing.
 */
class PartnerStockKeepAsStoredCommand extends Command
{
    protected $signature = 'partner-stock:keep-as-stored {order : The order reference} {--apply : Keep it as stored}';

    protected $description = 'Keep a never-shipped purchase from before the store-or-deliver choice as the Partner\'s stored stock instead of shipping it';

    public function handle(KeepLegacyPurchaseStored $keep, ReversePartnerPurchase $purchases): int
    {
        $order = Order::query()->with('businessAccount:id,name')->where('reference', is_string($reference = $this->argument('order')) ? $reference : '')->first();

        if (! $order instanceof Order) {
            $this->components->error('No order has that reference.');

            return self::FAILURE;
        }

        $this->table(['BPC', 'Units', 'In the Partner\'s stock'], array_map(
            fn (array $line) => [$line['item']->sku, $line['item']->quantity, $line['reversed'] ? 'taken back' : $line['credited']],
            $purchases->lines($order),
        ));

        $this->line(sprintf(
            '%s for %s: status %s, fulfilment %s, delivery %s.',
            $order->reference, $order->businessAccount->name ?? '—',
            $order->status->value, $order->fulfillment_status->value, $order->delivery_status->value,
        ));

        try {
            if (! $this->option('apply')) {
                $keep->refuseUnlessEligible($order);
                $this->components->info('It can be kept as stored: its units stay in the Partner\'s stock and it ends as Warehoused, with nothing to ship. Nothing was changed.');

                return self::SUCCESS;
            }

            $stored = $keep->handle($order, $order->reference.': bought before the store-or-deliver choice and never shipped; kept at Banij Warehouse as the Partner\'s own stock (owner\'s decision of 2026-12-15).');
        } catch (OrderRefused $refused) {
            $this->components->error('Cannot be kept as stored. '.$refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info($stored
            ? $order->reference.' is now Warehoused at Banij. Its units stay in the Partner\'s stock; nothing will ship.'
            : $order->reference.' was already Warehoused. Nothing was changed.');

        return self::SUCCESS;
    }
}
