<?php

namespace App\Console\Commands;

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Support\Money\Money;
use Illuminate\Console\Command;

/**
 * `php artisan orders:partial-deliveries` — every partly delivered order whose
 * kept units nobody has recorded (D74), and what its Partner was already paid for
 * it: until 2026-12-16 such an order was credited as if everything had been kept.
 *
 * Reads only. Each is settled on its own page, by recording what the customer
 * kept; a profit already credited is then taken back as far as it was not earned.
 *
 * Business names are shown; no customer's details are.
 */
class PartialDeliveriesCommand extends Command
{
    protected $signature = 'orders:partial-deliveries';

    protected $description = 'List partly delivered orders with nothing recorded about what was kept, and any profit already paid on them (read-only)';

    public function handle(): int
    {
        $rows = [];
        $paidOrders = 0;
        $paid = Money::zero();

        Order::query()
            ->where('delivery_status', OrderDeliveryStatus::PartiallyDelivered->value)
            ->whereNull('cancelled_at')
            ->with('businessAccount:id,name')
            ->chunkById(200, function ($orders) use (&$rows, &$paidOrders, &$paid): void {
                foreach ($orders as $order) {
                    if (! OrderDeliveryOutcome::awaitsCount($order)) {
                        continue;
                    }

                    $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first();
                    $credited = $profit?->status === StorefrontProfitStatus::Released ? $profit->netCredited() : null;

                    if ($credited?->isPositive() === true) {
                        $paidOrders++;
                        $paid = $paid->plus($credited);
                    }

                    $since = OrderDeliveryStatusChange::query()
                        ->where('order_id', $order->id)
                        ->where('new_status', OrderDeliveryStatus::PartiallyDelivered->value)
                        ->orderBy('id')
                        ->first();

                    $rows[] = [
                        $order->reference,
                        $order->source->value,
                        $order->businessAccount->name ?? '—',
                        $since?->changed_at->toDateString() ?? '—',
                        $order->total->toDecimal(),
                        $profit?->status->value ?? 'none',
                        $credited?->toDecimal() ?? '0.00',
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No partly delivered order is waiting for what its customer kept. Nothing was written.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Kind', 'Business', 'Partly delivered', 'Order total', 'Profit', 'Already paid'], $rows);
        $this->components->twoColumnDetail('Waiting for what the customer kept', (string) count($rows));
        $this->components->twoColumnDetail('Of them, already paid a profit', $paidOrders.' ('.$paid->toDecimal().')');
        $this->components->info('Read-only: nothing was written.');

        return self::SUCCESS;
    }
}
