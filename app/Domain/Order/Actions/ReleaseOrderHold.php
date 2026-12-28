<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\CustomerDeadline;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Risk\Actions\ReviewHeldOrder;
use App\Domain\Risk\OrderHolds;
use App\Domain\Supplier\Actions\ReleaseSupplierPayableHold;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Let a held order go on, from exactly the step it was held at (D50).
 *
 * The step comes from what {@see HoldOrder} remembered. An order fraud
 * protection held is let through by its own review, which commits the stock it
 * kept waiting; an order held before steps were remembered goes back to the
 * step its fulfilment track allows first.
 *
 * One still waiting for its customer gives them new time to pay or to confirm
 * ({@see CustomerDeadline}): theirs ran on while it was held, and on it the order was
 * cancelled within the minute (found 2026-12-27).
 *
 * What Banij owes the vendors of an order its payment put on hold was held with it, and
 * goes on with it too ({@see ReleaseSupplierPayableHold}, found 2026-12-28).
 */
class ReleaseOrderHold
{
    public function __construct(
        protected AdvanceOrderFulfilmentStatus $fulfilment,
        protected ReviewHeldOrder $review,
        protected OrderHolds $holds,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ResumeHeldPaidOrder $resumePaid,
        protected CustomerDeadline $deadline,
        protected StockReservations $reservations,
        protected ReleaseSupplierPayableHold $vendorPayments,
    ) {}

    /**
     * @throws StoreOrderRefused
     */
    public function handle(Order $order, User $actor, ?string $note = null): Order
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        // Held by fraud protection: its own review lets it through.
        if ($this->holds->isHeld($order->refresh())) {
            return $this->review->release($order, $actor, $note);
        }

        return $this->database->transaction(function () use ($order, $actor, $note): Order {
            // Its vendor orders before itself, as whatever moves one of them locks them: a
            // vendor turning one down at this moment is waited for, not run into.
            SupplierFulfilmentCommitment::query()->ofOrder($order)->orderBy('id')->lockForUpdate()->get('id');

            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->stage !== OrderStage::OnHold) {
                throw new StoreOrderRefused(__('orders.hold.not_held'));
            }

            $resume = is_array($locked->hold_resume) ? $locked->hold_resume : null;
            $reason = $note ?? __('orders.hold.released_reason');
            $step = $locked->stepBeforeHold();

            // While it still says when it was held: what was left to them then is counted from that.
            $this->giveNewTime($locked, $step);
            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'hold_resume' => null]);

            if (ResumeHeldPaidOrder::applies($locked)) {
                // Held when its payment settled without its stock: it goes on as paid (2026-12-15).
                $this->resumePaid->handle($locked, $actor, $reason);
            } elseif ($locked->status === OrderStatus::OnHold) {
                $locked->moveTo(
                    $step,
                    new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'orders.notes.hold_released'),
                    OrderStatusChangeSource::Staff,
                );
            } else {
                $locked->save();

                $to = OrderFulfillmentStatus::tryFrom((string) ($resume['value'] ?? ''))
                    ?? $locked->fulfillment_status->transitionsTo()[0];

                if ($locked->fulfillment_status === OrderFulfillmentStatus::OnHold) {
                    $this->fulfilment->handle($locked, $to, $actor, $reason);
                }
            }

            // Last, once nothing can refuse any more: it may pay a vendor.
            $this->vendorPayments->handle($locked, $actor);

            $this->audit->handle(new AuditEntry(
                action: 'order.hold_released',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['stage' => OrderStage::OnHold->value],
                after: $resume,
                reason: $note,
                module: PermissionModule::Order->value,
            ));

            return $locked->refresh();
        });
    }

    /**
     * New time for the customer of an order that nobody has paid for or confirmed yet:
     * its payment open until then, and its stock, kept while it was held, set aside no
     * longer than that.
     */
    protected function giveNewTime(Order $order, OrderStatus $step): void
    {
        $payment = $order->payment()->lockForUpdate()->first();

        // Paid while it was held, or never on a clock: there is no time to renew.
        if ($payment?->expires_at === null || ! in_array($payment->status, PaymentStatus::open(), true)) {
            return;
        }

        // The end of what was left to them when it was held, counted from now.
        $end = $payment->expires_at->addSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS);
        $left = $order->held_at === null ? 0 : (int) $order->held_at->diffInSeconds($end, false);
        $until = $this->deadline->from($step, CarbonImmutable::now()->addSeconds($left));

        if ($until === null) {
            return;
        }

        foreach ($order->items()->with('stockReservation')->get() as $item) {
            foreach (OrderLineReservation::active($item) as $reservation) {
                $this->reservations->holdUntil($reservation, $until);
            }
        }

        // Closed the same margin before the stock is let go as a new order's.
        $payment->forceFill(['expires_at' => $until->subSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS)])->save();
        $order->setRelation('payment', $payment);
    }
}
