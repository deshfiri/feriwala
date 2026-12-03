<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\OrderHolds;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * Stop an order that is confirmed or paid and not yet being worked on (D47):
 * by hand, or when what a courier service answered makes it too risky.
 */
class HoldOrderForReview
{
    public function __construct(
        protected OrderHolds $holds,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @throws StoreOrderRefused
     */
    public function byStaff(Order $order, User $actor, string $note): Order
    {
        return $this->database->transaction(function () use ($order, $actor, $note): Order {
            $locked = $this->lock($order);

            if ($locked->source !== OrderSource::Website || ! in_array($locked->status, OrderHolds::HOLDABLE, true)) {
                throw new StoreOrderRefused(__('fraud.refused.cannot_hold'));
            }

            $this->holds->hold($locked, $locked->status, $actor, trim($note));
            $this->audit->handle(new AuditEntry(
                action: 'order.risk_held',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                reason: trim($note),
                accountId: $locked->business_account_id,
                module: 'fraud_protection',
            ));

            return $locked;
        });
    }

    /** When it should wait and still can. @return bool whether it was stopped */
    public function ifRisky(Order $order): bool
    {
        return $this->database->transaction(function () use ($order): bool {
            $locked = $this->lock($order);

            if (! in_array($locked->status, OrderHolds::HOLDABLE, true) || ! $this->holds->wants($locked)) {
                return false;
            }

            $this->holds->hold($locked, $locked->status);

            return true;
        });
    }

    protected function lock(Order $order): Order
    {
        /** @var Order $locked */
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

        return $locked;
    }
}
