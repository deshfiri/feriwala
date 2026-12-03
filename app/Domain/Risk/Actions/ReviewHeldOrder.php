<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\OrderHolds;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;

/**
 * Decide about a held order (D47): let it through, or cancel it.
 *
 * Letting it through puts it where it would have been — confirming a
 * cash-on-delivery order takes its stock now, as its confirmation would have.
 * Cancelling is the ordinary cancellation, stock and money rules and all.
 */
class ReviewHeldOrder
{
    public function __construct(
        protected OrderHolds $holds,
        protected ConfirmCodOrder $confirmation,
        protected CancelStoreOrder $cancel,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @throws StoreOrderRefused
     */
    public function release(Order $order, User $actor, ?string $note = null, bool $asPartner = false): Order
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        try {
            return $this->database->transaction(function () use ($order, $actor, $note, $asPartner): Order {
                /** @var Order $locked */
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

                if (! $this->holds->isHeld($locked)) {
                    throw new StoreOrderRefused(__('fraud.refused.not_held'));
                }

                $resume = $this->holds->of($locked)->resume_status ?? OrderStatus::Confirmed;

                if ($resume === OrderStatus::Confirmed) {
                    $this->confirmation->commitHeldStock($locked);
                }

                $this->holds->close($locked, RiskHoldState::Released, $actor, $note);
                $locked->forceFill(['held_at' => null, 'hold_reason' => null]);
                $locked->moveTo(
                    $resume,
                    new StatusChange(actorId: $actor->id, reason: $note ?? 'Reviewed and let through.', publicNote: 'orders.notes.review_passed'),
                    $asPartner ? OrderStatusChangeSource::Account : OrderStatusChangeSource::Staff,
                );
                $this->record('order.risk_released', $locked, $actor, $note);

                return $locked;
            });
        } catch (WebsiteOrderRefused) {
            // The stock it was holding is gone.
            throw new StoreOrderRefused(__('fraud.refused.stock_gone'));
        }
    }

    /**
     * @throws StoreOrderRefused
     */
    public function reject(Order $order, User $actor, string $reason, bool $asPartner = false): Order
    {
        if (! $this->holds->isHeld($order->refresh())) {
            throw new StoreOrderRefused(__('fraud.refused.not_held'));
        }

        return $this->database->transaction(function () use ($order, $actor, $reason, $asPartner): Order {
            [$cancelled] = $this->cancel->handle(
                $order,
                $actor,
                $reason,
                source: $asPartner ? OrderStatusChangeSource::Account : OrderStatusChangeSource::Staff,
            );
            $this->record('order.risk_rejected', $cancelled, $actor, $reason);

            return $cancelled;
        });
    }

    protected function record(string $action, Order $order, User $actor, ?string $reason): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Order::class,
            auditableId: $order->id,
            reason: $reason,
            accountId: $order->business_account_id,
            module: 'fraud_protection',
        ));
    }
}
