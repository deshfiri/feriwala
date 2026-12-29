<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Move an order's delivery status by hand (§18, §21).
 *
 * A reason is required for a hold, a cancellation, a failed-delivery or a
 * return — every move that stops the normal path and needs explaining.
 * {@see RollUpOrderStatus} runs in the same transaction: reaching `Delivered`
 * here is what moves the order's own status to `Delivered`.
 *
 * {@see SynchronizeSupplierPayablesWithDelivery} also runs in the same
 * transaction: reaching `Delivered` is what marks every Supplier payable on
 * the order delivered (closes P13-26), and reaching `Cancelled` or `Returned`
 * withdraws what Vendors still have for it, and cancels what is `Pending`.
 *
 * {@see TrackCourierReturn} runs in the same transaction too: an undelivered
 * order that went out with a courier is expected back, and one sent again or
 * delivered after all is not.
 *
 * {@see ReleaseUnitsVendorReplaced} runs in the same transaction on every move of a
 * parcel that has left: Banij's own units set aside for a line a vendor supplied go back
 * on sale, once.
 *
 * {@see SynchronizeOrderProceedsWithDelivery} runs here too (D-new):
 * reaching `Delivered` records the "delivered" half of a Non-Conditional
 * order's reseller-earning eligibility — never, by itself, what credits a
 * reseller's wallet.
 */
class AdvanceOrderDeliveryStatus
{
    /** Moves that mean the parcel has left Banij: its units are on their way. */
    private const HANDED_OVER = [
        OrderDeliveryStatus::Shipped,
        OrderDeliveryStatus::InTransit,
        OrderDeliveryStatus::OutForDelivery,
        OrderDeliveryStatus::Delivered,
        OrderDeliveryStatus::PartiallyDelivered,
        OrderDeliveryStatus::FailedDelivery,
    ];

    /** @var array<int, OrderDeliveryStatus> */
    private const REASON_REQUIRED = [
        OrderDeliveryStatus::OnHold,
        OrderDeliveryStatus::Cancelled,
        OrderDeliveryStatus::FailedDelivery,
        OrderDeliveryStatus::ReturnRequested,
    ];

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected RollUpOrderStatus $rollUp,
        protected DispatchGate $dispatchGate,
        protected SynchronizeSupplierPayablesWithDelivery $supplierPayables,
        protected SynchronizeOrderProceedsWithDelivery $orderProceeds,
        protected SettleStorefrontProfit $storefrontProfit,
        protected TrackCourierReturn $courierReturns,
        protected CommitPartnerStockAtDispatch $partnerStockAtDispatch,
        protected ReleaseUnitsVendorReplaced $replacedUnits,
    ) {}

    public function handle(
        Order $order,
        OrderDeliveryStatus $to,
        ?User $actor,
        ?string $reason = null,
        OrderStatusChangeSource $source = OrderStatusChangeSource::Staff,
        // Where a recorded delivery outcome takes the order, when this is a step on its way.
        ?OrderDeliveryStatus $endingAt = null,
    ): OrderDeliveryStatusChange {
        // Every order, Storefront ones included, books and hands over through the one gate (D50).
        $reason = $reason === null ? null : trim($reason);

        if (in_array($to, self::REASON_REQUIRED, true) && ($reason === null || $reason === '')) {
            throw new InvalidArgumentException('A reason is required for this move.');
        }

        return $this->database->transaction(function () use ($order, $to, $actor, $reason, $source, $endingAt) {
            // A move that may withdraw what vendors have for it: their orders before itself,
            // as whatever moves one of them locks them.
            if (in_array($to, SynchronizeSupplierPayablesWithDelivery::ENDS, true)) {
                SupplierFulfilmentCommitment::lockOfOrder($order);
            }

            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // Asked of the locked row: fulfilment may have moved since this order was loaded.
            if ($this->dispatchGate->blocksDelivery($locked, $to, $endingAt)) {
                throw new InvalidArgumentException($this->dispatchGate->refusal($locked));
            }

            // "Send my stock to me" (2026-12-15): the Partner's own units it holds go on
            // their way at handover, whether staff or the courier moved it.
            if ($locked->shipsPartnerStock() && in_array($to, self::HANDED_OVER, true)) {
                try {
                    $this->partnerStockAtDispatch->handle($locked);
                } catch (StoreOrderRefused $refused) {
                    throw new InvalidArgumentException($refused->getMessage());
                }
            }

            /** @var OrderDeliveryStatusChange $entry */
            $entry = $locked->moveDeliveryTo(
                $to,
                new StatusChange(actorId: $actor?->id, reason: $reason),
                $source,
            );

            $this->rollUp->handle($locked);

            // Before its return is opened or counted, so what comes back is only what went out.
            if (in_array($to, self::HANDED_OVER, true)) {
                $this->replacedUnits->handle($locked, $actor);
            }

            $this->supplierPayables->handle($locked, $to, $reason, $actor);
            $this->orderProceeds->handle($locked, $to);

            // Undelivered after going out with a courier: the parcel is expected back in Returns.
            $this->courierReturns->handle($locked, $to);

            // The Partner's Storefront profit reads Delivered from the history
            // row just written; brought up to date once this commits.
            $this->storefrontProfit->syncAfterCommit($locked);

            // An exchange's replacement delivered: its cash on delivery is in, and
            // the Partner's share of the price difference starts its hold; sent
            // back, the share is held back (D35, amended 2027-01-16).
            if ($locked->source === OrderSource::Exchange) {
                app(SettleExchangeShare::class)->deliveryMoved($locked, $to);
            }

            $this->audit->handle(new AuditEntry(
                action: 'order.delivery_status.advanced',
                actorId: $actor?->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['delivery_status' => $entry->previous_status?->value],
                after: ['delivery_status' => $entry->new_status->value],
                reason: $reason,
                module: PermissionModule::Order->value,
            ));

            return $entry;
        });
    }
}
