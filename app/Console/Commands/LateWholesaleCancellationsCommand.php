<?php

namespace App\Console\Commands;

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderFulfillmentStatusChange;
use App\Domain\Order\Models\OrderStatusChange;
use App\Domain\Wallet\WalletPaymentMethod;
use Illuminate\Console\Command;

/**
 * `php artisan orders:late-wholesale-cancellations` — paid wholesale orders the
 * business cancelled itself, and was refunded for, after Banij had already
 * started on them (the gap closed on 2026-12-14, PR #114: a wholesale order's
 * own status stays Paid while its fulfilment and delivery move, so the cancel
 * did not see that work had begun).
 *
 * For each: what was refunded, how it had been paid, and where its fulfilment
 * and delivery stood when it was cancelled, read from their histories. Reads
 * only; what to do about each is the owner's decision.
 *
 * "Send my stock to me" may be cancelled until packed, so for those only a
 * cancel after packing counts.
 */
class LateWholesaleCancellationsCommand extends Command
{
    protected $signature = 'orders:late-wholesale-cancellations';

    protected $description = 'List paid wholesale orders the business cancelled after Banij had started on them (reads only)';

    /** Fulfilment steps that mean Banij had started on an ordinary purchase. */
    private const STARTED = [
        OrderFulfillmentStatus::Processing, OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing,
        OrderFulfillmentStatus::ReadyForDispatch, OrderFulfillmentStatus::PartiallyFulfilled, OrderFulfillmentStatus::Fulfilled,
    ];

    /** For "Send my stock to me": packed or further. */
    private const PACKED = [
        OrderFulfillmentStatus::ReadyForDispatch, OrderFulfillmentStatus::PartiallyFulfilled, OrderFulfillmentStatus::Fulfilled,
    ];

    /** Delivery statuses at which nothing had left or been booked. */
    private const NOT_UNDER_WAY = [OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::OnHold, OrderDeliveryStatus::Cancelled];

    public function handle(): int
    {
        $rows = [];

        Order::query()
            ->where('source', OrderSource::ErpWholesale->value)
            ->whereNotNull('paid_at')
            ->whereNotNull('cancelled_at')
            ->with(['businessAccount:id,name', 'payment'])
            ->orderBy('cancelled_at')
            ->chunkById(200, function ($orders) use (&$rows) {
                foreach ($orders as $order) {
                    /** @var OrderStatusChange|null $cancel */
                    $cancel = $order->statusHistory()
                        ->where('new_status', OrderStatus::RefundPending->value)
                        ->where('source', OrderStatusChangeSource::Account->value)
                        ->first();

                    if ($cancel === null) {
                        continue;
                    }

                    /** @var OrderFulfillmentStatusChange|null $fulfilment */
                    $fulfilment = $order->fulfillmentStatusHistory()->where('changed_at', '<=', $cancel->changed_at)->reorder('id', 'desc')->first();
                    /** @var OrderDeliveryStatusChange|null $delivery */
                    $delivery = $order->deliveryStatusHistory()->where('changed_at', '<=', $cancel->changed_at)->reorder('id', 'desc')->first();

                    $fulfilmentThen = $fulfilment?->new_status;
                    $deliveryThen = $delivery?->new_status;

                    $started = in_array($fulfilmentThen, $order->shipsPartnerStock() ? self::PACKED : self::STARTED, true)
                        || ($deliveryThen !== null && ! in_array($deliveryThen, self::NOT_UNDER_WAY, true));

                    if (! $started) {
                        continue;
                    }

                    $rows[] = [
                        $order->reference,
                        $order->businessAccount->name ?? '—',
                        $order->payment?->amount->toDecimal() ?? '—',
                        WalletPaymentMethod::is($order->payment?->gateway) ? 'wallet' : 'online',
                        $cancel->changed_at->toDateTimeString(),
                        $fulfilmentThen->value ?? 'not started',
                        $deliveryThen->value ?? 'not shipped',
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No paid wholesale order was cancelled by its business after Banij had started on it.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Business', 'Refunded', 'Paid with', 'Cancelled at', 'Fulfilment then', 'Delivery then'], $rows);
        $this->components->warn(count($rows).' order(s) were cancelled after Banij had started on them. Nothing was changed.');

        return self::SUCCESS;
    }
}
