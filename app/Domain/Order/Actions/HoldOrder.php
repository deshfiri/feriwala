<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Stop an order by hand, at whatever step it is, until somebody lets it go on
 * ({@see ReleaseOrderHold}) — which puts it back on exactly that step (D50).
 *
 * Only an order still in Banij's hands can be held: once the parcel is with
 * the courier, stopping it is the courier's business. Where it stopped is kept
 * on the order (`hold_resume`), and stock it set aside stays set aside.
 *
 * A Storefront order is held on its own status; any other order on its
 * fulfilment track, the track its steps move.
 */
class HoldOrder
{
    /** The stages an order can be held at. */
    public const HOLDABLE = [OrderStage::Pending, OrderStage::Confirmed, OrderStage::Processing, OrderStage::Packed];

    public function __construct(
        protected AdvanceOrderFulfilmentStatus $fulfilment,
        protected StockReservations $reservations,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return bool whether this call held it (false: it was already on hold)
     *
     * @throws StoreOrderRefused
     */
    public function handle(Order $order, User $actor, string $reason): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new StoreOrderRefused(__('orders.hold.reason_required'));
        }

        return $this->database->transaction(function () use ($order, $actor, $reason): bool {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->stage === OrderStage::OnHold) {
                return false;
            }

            if (! in_array($locked->stage, self::HOLDABLE, true)) {
                throw new StoreOrderRefused(__('orders.hold.cannot_hold'));
            }

            $storefront = $locked->source === OrderSource::Website;
            $resume = $storefront
                ? ['track' => 'status', 'value' => $locked->status->value]
                : ['track' => 'fulfillment_status', 'value' => $locked->fulfillment_status->value];

            // What it set aside waits with it.
            foreach ($locked->items()->with('stockReservation')->get() as $item) {
                $reservation = OrderLineReservation::current($item);

                if ($reservation?->status === StockReservationStatus::Active) {
                    $this->reservations->extend($reservation, CarbonImmutable::now()->addYear());
                }
            }

            $locked->forceFill(['held_at' => CarbonImmutable::now(), 'hold_reason' => $reason, 'hold_resume' => $resume]);

            if ($storefront) {
                $locked->moveTo(
                    OrderStatus::OnHold,
                    new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'orders.notes.on_hold'),
                    OrderStatusChangeSource::Staff,
                );
            } else {
                $locked->save();
                $this->fulfilment->handle($locked, OrderFulfillmentStatus::OnHold, $actor, $reason);
            }

            $this->audit->handle(new AuditEntry(
                action: 'order.held',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: $resume,
                after: ['stage' => OrderStage::OnHold->value],
                reason: $reason,
                module: PermissionModule::Order->value,
            ));

            return true;
        });
    }
}
