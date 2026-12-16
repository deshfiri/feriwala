<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;

/**
 * Keep a purchase from before the store-or-deliver choice at Banij Warehouse,
 * as the Partner's own stock, instead of shipping it (My Products decision 4,
 * approved 2026-12-14: "keep never-shipped as stored").
 *
 * Such a purchase was credited to the Partner's stock when it was paid, as
 * every purchase then was, and was also due to ship. Shipping it now would give
 * the Partner the goods and leave the same units in their stock. This ends it
 * the way a purchase stored by choice ends ({@see StoreWholesalePurchase}):
 * Banij's own stock records the units as sold to the Partner, and the order is
 * Stored -- complete, with nothing to ship, and out of every fulfilment list.
 * Staff do it from the order page, also for one on hold (2026-12-16).
 *
 * Only for an order nothing has left: paid, not cancelled, never booked with a
 * courier or shipped, nothing fulfilled, and every line's units in the
 * Partner's stock. Anything else is refused and nothing changes. A Stored order
 * is left as it is.
 */
class KeepLegacyPurchaseStored
{
    public function __construct(
        protected DatabaseManager $database,
        protected ReversePartnerPurchase $purchases,
        protected StoreWholesalePurchase $store,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @return bool whether this call stored it (false: it already was)
     *
     * @throws OrderRefused when the order is not a never-shipped purchase from before the choice
     */
    public function handle(Order $order, string $reason, ?User $actor = null): bool
    {
        return $this->database->transaction(function () use ($order, $reason, $actor): bool {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->status === OrderStatus::Stored) {
                return false;
            }

            $this->refuseUnlessEligible($locked);

            // A hold ends with it: there is nothing left to let go on.
            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'hold_resume' => null]);

            $this->store->markStored(
                $locked,
                new StatusChange(actorId: $actor?->id, reason: $reason, publicNote: 'orders.notes.stored'),
                $actor === null ? OrderStatusChangeSource::System : OrderStatusChangeSource::Staff,
            );

            $this->audit->handle(new AuditEntry(
                action: 'orders.legacy_purchase_kept_stored',
                actorId: $actor?->id,
                actorType: $actor === null ? 'system' : 'user',
                actorLabel: $actor === null ? 'partner-stock:keep-as-stored' : null,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['status' => OrderStatus::Paid->value, 'fulfillment_status' => $locked->fulfillment_status->value],
                after: ['status' => OrderStatus::Stored->value],
                reason: $reason,
                module: 'orders',
            ));

            $order->setRawAttributes($locked->refresh()->getAttributes(), sync: true);

            return true;
        });
    }

    /** Whether it can be kept, for the order page. */
    public function may(Order $order): bool
    {
        try {
            $this->refuseUnlessEligible($order);
        } catch (OrderRefused) {
            return false;
        }

        return true;
    }

    /**
     * @throws OrderRefused
     */
    public function refuseUnlessEligible(Order $order): void
    {
        $reason = match (true) {
            $order->source !== OrderSource::ErpWholesale => 'It is not a wholesale purchase.',
            $order->wholesale_destination !== null => 'It was placed with the store-or-deliver choice; it is not from before it.',
            $order->shipsPartnerStock() => 'It sends the Partner their own stock.',
            $order->status !== OrderStatus::Paid || $order->paid_at === null || $order->cancelled_at !== null => 'It is not paid and open (status: '.$order->status->value.').',
            $order->delivery_status !== OrderDeliveryStatus::NotShipped || $order->courier_status !== OrderCourierStatus::Unassigned => 'It has been booked with a courier or shipped.',
            in_array($order->fulfillment_status, [OrderFulfillmentStatus::PartiallyFulfilled, OrderFulfillmentStatus::Fulfilled], true) => 'Some of it has been fulfilled.',
            ! $this->allCredited($order) => 'Not every line\'s units are in the Partner\'s stock.',
            default => null,
        };

        if ($reason !== null) {
            throw new OrderRefused($order->reference.': '.$reason, 'order');
        }
    }

    /**
     * Every line was credited to the Partner's stock in full and never taken back.
     */
    protected function allCredited(Order $order): bool
    {
        $lines = $this->purchases->lines($order);
        $items = $order->items()->get();

        if ($items->isEmpty() || count($lines) !== $items->count()) {
            return false;
        }

        foreach ($lines as $line) {
            if ($line['reversed'] || $line['credited'] !== $line['item']->quantity) {
                return false;
            }
        }

        return true;
    }
}
