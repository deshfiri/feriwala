<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * An order that was on hold goes on, and what Banij owes its vendors with it (D131,
 * found 2026-12-28: nothing took a payable off hold, so its vendor was never paid).
 *
 * The other half of {@see HoldSupplierPayable}, and of {@see ReleaseOrderHold}, which
 * calls it. A payable on hold notes nothing and is not paid, so what happened meanwhile
 * is caught up with here: the customer's payment, a delivery, and goods Banij approved,
 * which are paid for now ({@see PaySupplierForApprovedGoods}).
 *
 * Call it in the transaction that lets the order go on, last. Only what is on hold is
 * touched, under its lock, so asking twice pays nobody twice. The vendor orders are locked
 * before their payables, as Banij's check of the goods locks them.
 *
 * A payment held with an order that ended while Banij had the vendor's goods comes off hold
 * too, and only that one ({@see forGoodsWithBanij()}): what Banij approves is owed all the
 * same (2026-12-29).
 */
class ReleaseSupplierPayableHold
{
    /** What the payable's history says, which its vendor reads too: never the note staff left on the order. */
    public const REASON = 'The order went on, so this payment is no longer on hold.';

    /** The same, where the order ended while Banij had the goods. */
    public const GOODS_WITH_BANIJ = 'Banij has the goods, so this payment is no longer on hold.';

    public function __construct(
        protected EvaluateSupplierPayableEligibility $eligibility,
        protected PaySupplierForApprovedGoods $pay,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  User|null  $actor  who let the order go on; null when the system catches up with one that went on before
     * @return int how many came off hold
     */
    public function handle(Order $order, ?User $actor): int
    {
        return $this->database->transaction(function () use ($order, $actor): int {
            $vendorOrders = SupplierFulfilmentCommitment::query()->ofOrder($order)->with('receipt')->orderBy('id')->lockForUpdate()->get();

            $held = SupplierPayable::query()
                ->where('order_id', $order->id)
                ->where('status', PayableStatus::OnHold->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($held->isEmpty()) {
                return 0;
            }

            $paidAt = $this->paidAt($order);
            $deliveredAt = $this->deliveredAt($order);

            foreach ($held as $payable) {
                $this->release($payable, $actor, self::REASON, $actor === null ? PayableChangeSource::System : PayableChangeSource::Staff);

                if ($paidAt !== null) {
                    $this->eligibility->markPaymentSettled($payable, $paidAt);
                }

                if ($deliveredAt !== null) {
                    $this->eligibility->markDelivered($payable, $deliveredAt);
                }
            }

            foreach ($vendorOrders as $vendorOrder) {
                if ($vendorOrder->receipt !== null) {
                    $this->pay->handle($vendorOrder, $vendorOrder->receipt);
                }
            }

            return $held->count();
        });
    }

    /**
     * What Banij owes for goods it has, whose order ended: held no more, and paid now for
     * what Banij approved already. In the caller's transaction, the vendor order locked.
     */
    public function forGoodsWithBanij(SupplierFulfilmentCommitment $vendorOrder, SupplierPayable $payable, ?User $actor): void
    {
        /** @var SupplierPayable $locked */
        $locked = SupplierPayable::query()->lockForUpdate()->findOrFail($payable->id);

        if ($locked->status === PayableStatus::OnHold) {
            $this->release($locked, $actor, self::GOODS_WITH_BANIJ, PayableChangeSource::System);
        }

        if ($vendorOrder->receipt !== null) {
            $this->pay->handle($vendorOrder, $vendorOrder->receipt);
        }
    }

    protected function release(SupplierPayable $payable, ?User $actor, string $reason, PayableChangeSource $source): void
    {
        $payable->forceFill(['held_at' => null, 'hold_reason' => null]);

        $payable->transitionWithHistory(
            PayableStatus::Pending,
            new StatusChange(actorId: $actor?->id, reason: $reason),
            ['source' => $source],
        );

        $this->audit->handle(new AuditEntry(
            action: 'supplier_payable.hold_released',
            actorId: $actor?->id,
            auditableType: SupplierPayable::class,
            auditableId: $payable->id,
            reason: $reason,
            accountId: $payable->supplier_id,
            module: PermissionModule::SupplierPayable->value,
        ));
    }

    /** When the customer's payment arrived, if it has. */
    public function paidAt(Order $order): ?CarbonImmutable
    {
        $payment = $order->payment()->first();

        return $payment?->status->isSettled() === true ? $payment->completed_at ?? CarbonImmutable::now() : null;
    }

    /** When the order was delivered, if it is. */
    public function deliveredAt(Order $order): ?CarbonImmutable
    {
        if ($order->delivery_status !== OrderDeliveryStatus::Delivered) {
            return null;
        }

        return $order->deliveryStatusHistory()->where('new_status', OrderDeliveryStatus::Delivered->value)->first()->changed_at ?? CarbonImmutable::now();
    }
}
