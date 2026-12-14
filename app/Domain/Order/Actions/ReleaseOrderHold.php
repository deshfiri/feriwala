<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Actions\ReviewHeldOrder;
use App\Domain\Risk\OrderHolds;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;

/**
 * Let a held order go on, from exactly the step it was held at (D50).
 *
 * The step comes from what {@see HoldOrder} remembered. An order fraud
 * protection held is let through by its own review, which commits the stock it
 * kept waiting; an order held before steps were remembered goes back to the
 * step its fulfilment track allows first.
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
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->stage !== OrderStage::OnHold) {
                throw new StoreOrderRefused(__('orders.hold.not_held'));
            }

            $resume = is_array($locked->hold_resume) ? $locked->hold_resume : null;
            $reason = $note ?? __('orders.hold.released_reason');

            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'hold_resume' => null]);

            if (ResumeHeldPaidOrder::applies($locked)) {
                // Held when its payment settled without its stock: it goes on as paid (2026-12-15).
                $this->resumePaid->handle($locked, $actor, $reason);
            } elseif ($locked->status === OrderStatus::OnHold) {
                $to = OrderStatus::tryFrom((string) ($resume['value'] ?? '')) ?? OrderStatus::Confirmed;

                $locked->moveTo(
                    $to,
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
}
