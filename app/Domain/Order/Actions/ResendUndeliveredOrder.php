<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\DeliveryAttemptLimit;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Send an undelivered order out again (D56).
 *
 * Only an order whose delivery failed, and was never delivered, can be sent
 * again, and only up to the configured number of attempts. After that, staff
 * refund or cancel it instead.
 *
 * The extra trip has a cost, and staff say who bears it each time — there is no
 * default. It is charged like any other delivery charge (D55): a Partner's from
 * the wallet, or outstanding until it can be; Banij's recorded; a customer's or
 * a courier's recoverable from them. A free resend charges nothing.
 *
 * The order goes back to "Courier assigned", and the attempt that starts is
 * recorded, so the charges of the failed attempt stand whatever the new one's
 * outcome turns out to be.
 *
 * A parcel that came back and was counted into stock goes out from there again
 * ({@see takeOutAgain()}).
 */
class ResendUndeliveredOrder
{
    public function __construct(
        protected DatabaseManager $database,
        protected DeliveryAttemptLimit $limit,
        protected DeliveryOutcomeSettlement $settlement,
        protected AdvanceOrderDeliveryStatus $advance,
        protected AdvanceOrderCourierStatus $courier,
        protected PostDeliveryCharge $charges,
        protected RecordAuditLog $audit,
        protected StockLedger $ledger,
        protected SupplierStockLedger $vendorLedger,
        protected DispatchGate $gate,
    ) {}

    /**
     * @param  array<string, Money>  $split  Each party's part when responsibility is shared.
     */
    public function handle(
        User $actor,
        Order $order,
        Money $charge,
        ?ChargeResponsibility $responsibility,
        array $split,
        string $reason,
    ): OrderRedelivery {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('undelivered.refused.reason_required'));
        }

        return $this->database->transaction(function () use ($actor, $order, $charge, $responsibility, $split, $reason) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $this->check($locked);

            if ($charge->isNegative() || $charge->currency->value !== $locked->currency_code) {
                throw new InvalidArgumentException(__('undelivered.refused.charge_invalid'));
            }

            $parts = [];

            if ($charge->isPositive()) {
                if ($responsibility === null) {
                    throw new InvalidArgumentException(__('undelivered.refused.responsibility_required', ['amount' => $charge->toDecimal()]));
                }

                $parts = $this->settlement->split($responsibility, $split, $charge);
            }

            $attempt = OrderRedelivery::currentAttempt($locked) + 1;
            $before = $locked->delivery_status;
            $lastSent = OrderRedelivery::query()->where('order_id', $locked->id)->max('created_at');

            /** @var OrderRedelivery $redelivery */
            $redelivery = OrderRedelivery::create([
                'order_id' => $locked->id,
                'attempt' => $attempt,
                'delivery_status_before' => $before,
                'currency_code' => $locked->currency_code,
                'charge_amount' => $charge,
                'responsibility' => $charge->isPositive() ? $responsibility : null,
                'responsibility_split' => $responsibility === ChargeResponsibility::Shared
                    ? array_map(fn (Money $amount) => $amount->toDecimal(), $parts)
                    : null,
                'reason' => $reason,
                'actor_id' => $actor->id,
                'created_at' => now(),
            ]);

            foreach ($parts as $party => $amount) {
                $this->charges->handle(
                    order: $locked,
                    kind: DeliveryChargeKind::Redelivery,
                    party: ChargeParty::from($party),
                    amount: $amount,
                    reason: __('undelivered.ledger.redelivery', ['attempt' => $attempt, 'order' => $locked->reference]),
                    actor: $actor,
                    subject: 'attempt-'.$attempt,
                );
            }

            $this->takeOutAgain($locked, $attempt, $lastSent, $actor);

            $history = __('undelivered.history.resent', ['attempt' => $attempt, 'reason' => $reason]);
            $this->advance->handle($locked, OrderDeliveryStatus::CourierAssigned, $actor, $history);

            // The courier's own failed attempt is retried the same way, when it says so.
            if ($locked->refresh()->courier_status === OrderCourierStatus::FailedDelivery) {
                $this->courier->handle($locked, OrderCourierStatus::Assigned, $actor, $history);
            }

            $this->audit->handle(new AuditEntry(
                action: 'order.redelivery_started',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['delivery_status' => $before->value, 'attempt' => $attempt - 1],
                after: [
                    'order' => $locked->reference,
                    'delivery_status' => OrderDeliveryStatus::CourierAssigned->value,
                    'attempt' => $attempt,
                    'charge' => $charge->toDecimal(),
                    'responsibility' => $redelivery->responsibility?->value,
                    'split' => $redelivery->responsibility_split,
                    'reason' => $reason,
                ],
                module: 'order',
            ));

            return $redelivery;
        });
    }

    /**
     * What came back from this attempt's parcel and was counted into stock: the
     * return lines received since the order was last sent.
     *
     * @return Collection<int, CourierReturnItem>
     */
    protected function receivedBack(Order $order, mixed $lastSent): Collection
    {
        return CourierReturnItem::query()
            ->with('orderItem.stockReservation')
            ->whereIn('courier_return_id', CourierReturn::query()
                ->where('order_id', $order->id)
                ->where('status', CourierReturnStatus::Received->value)
                ->when($lastSent !== null, fn ($query) => $query->where('opened_at', '>=', $lastSent))
                ->select('id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * A parcel of the Partner's own units, counted back into their stock: they are
     * not sent again from here. What they cost follows each order through its own
     * hold, and a resend would have them leave under the old one, losing it. The
     * Partner orders them again.
     */
    protected function partnerUnitsBack(Order $order): ?string
    {
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');

        foreach ($this->receivedBack($order, $lastSent) as $line) {
            if (! OrderLineReservation::wasGivenBack($line->orderItem) && OrderLineReservation::current($line->orderItem)?->isPartnerSourced() === true) {
                return $line->orderItem->sku;
            }
        }

        return null;
    }

    /**
     * The parcel that came back and was counted into stock goes out again with this
     * attempt (found 2026-12-17). Before, the order was sent again while the count
     * still had its units on the shelf, and a second parcel received put them back
     * a second time. All it held leaves the stock it came back to, Banij's or a
     * Vendor's: what was counted back in, what replaces a damaged unit, and what
     * replaces one lost on the way — a lost unit was never counted back, so it stays
     * where it was. Once per attempt, under a key.
     *
     * @throws InvalidArgumentException when the stock no longer has them
     */
    protected function takeOutAgain(Order $order, int $attempt, mixed $lastSent, User $actor): void
    {
        foreach ($this->receivedBack($order, $lastSent) as $line) {
            $units = $line->quantity_sent;
            $item = $line->orderItem;

            // Put back on sale by a cancellation already, not by this parcel: nothing goes out.
            if ($units < 1 || BoughtVendorGoods::nothingIsOut($item)) {
                continue;
            }

            $hold = OrderLineReservation::current($item);
            $refused = new InvalidArgumentException(__('undelivered.refused.stock_gone', ['sku' => $item->sku]));
            $key = 'redelivery:'.$order->public_id.':'.$attempt.':'.$line->public_id;
            $reason = $order->reference.': sent again, attempt '.$attempt.'.';
            $parts = OrderLineReservation::partPicks($item);
            $bought = BoughtVendorGoods::withParcel($item);

            // Bought from a vendor, and in Banij's warehouse since the parcel came back: they
            // leave it as they arrived, and never the vendor's stock (D131).
            if ($bought->isNotEmpty()) {
                $units -= $this->boughtOutAgain($bought, $units, $key, $reason, $order, $actor, $refused);

                if ($units < 1 || ($parts->isEmpty() && $hold?->isSupplierSourced() === true)) {
                    continue;
                }
            }

            // Parts picked from warehouses: each sends again what it sent.
            if ($parts->isNotEmpty()) {
                $this->partsOutAgain($parts, $units, $key, $reason, $order, $actor, $refused);

                continue;
            }

            if (! $hold instanceof StockReservation || $hold->isPartnerSourced()) {
                throw $refused;
            }

            try {
                if ($hold->isSupplierSourced()) {
                    // Committed to the order again: the one source the Vendor's ledger names for it.
                    $this->vendorLedger->move($hold->supplierStock ?? throw $refused, StockBucket::Available, StockBucket::Processing, $units, 'reservation_committed', reservationId: $hold->id, idempotencyKey: $key, reason: $reason);

                    continue;
                }

                $this->ledger->move($hold->item ?? throw $refused, StockBucket::Available, StockBucket::Processing, $units, StockMovementType::Adjustment, new MovementContext(
                    reason: $reason,
                    actorId: $actor->id,
                    sourceType: 'order_redelivery',
                    sourceId: $order->id,
                    idempotencyKey: $key,
                ));
            } catch (InventoryRefused) {
                throw $refused;
            }
        }
    }

    /**
     * What Banij bought from vendors for the line leaves the warehouse it came back to.
     *
     * @param  Collection<int, SupplierFulfilmentCommitment>  $vendorOrders
     * @return int how many units that is
     *
     * @throws InvalidArgumentException
     */
    protected function boughtOutAgain(Collection $vendorOrders, int $units, string $key, string $reason, Order $order, User $actor, InvalidArgumentException $refused): int
    {
        $left = $units;

        foreach ($vendorOrders as $vendorOrder) {
            $take = min($left, $vendorOrder->receipt->approved_quantity ?? 0);

            if ($take < 1) {
                continue;
            }

            try {
                $this->ledger->move(KeepApprovedGoods::stockFor($vendorOrder) ?? throw $refused, StockBucket::Available, null, $take, StockMovementType::Adjustment, new MovementContext(
                    reason: $reason,
                    actorId: $actor->id,
                    sourceType: 'order_redelivery',
                    sourceId: $order->id,
                    idempotencyKey: $key.':bought:'.$vendorOrder->public_id,
                ));
            } catch (InventoryRefused) {
                throw $refused;
            }

            $left -= $take;
        }

        return $units - $left;
    }

    /**
     * @param  Collection<int, StockReservation>  $parts
     *
     * @throws InvalidArgumentException
     */
    protected function partsOutAgain(Collection $parts, int $units, string $key, string $reason, Order $order, User $actor, InvalidArgumentException $refused): void
    {
        $left = $units;

        foreach ($parts as $hold) {
            $take = min($left, $hold->quantity);

            if ($take < 1) {
                continue;
            }

            try {
                $this->ledger->move($hold->item ?? throw $refused, StockBucket::Available, StockBucket::Processing, $take, StockMovementType::Adjustment, new MovementContext(
                    reason: $reason,
                    actorId: $actor->id,
                    sourceType: 'order_redelivery',
                    sourceId: $order->id,
                    idempotencyKey: $key.':'.$hold->id,
                ));
            } catch (InventoryRefused) {
                throw $refused;
            }

            $left -= $take;
        }

        if ($left > 0) {
            throw $refused;
        }
    }

    /**
     * Why this order cannot be sent again right now, or null when it can.
     */
    public function refusal(Order $order): ?string
    {
        // Failed, or failed and then stopped on hold: it goes out again from either.
        $failed = $order->delivery_status === OrderDeliveryStatus::FailedDelivery
            || ($order->delivery_status === OrderDeliveryStatus::OnHold && DispatchGate::failedSinceLastSent($order));

        if (! $failed || $this->settlement->wasDelivered($order)) {
            return __('undelivered.refused.not_failed');
        }

        // The order itself stopped for a look: it is let go on first.
        if ($order->delivery_status === OrderDeliveryStatus::OnHold && ! $this->gate->isOpen($order) && ! $this->gate->mayBook($order)) {
            return __('undelivered.refused.order_held');
        }

        if (OrderUndeliveredRefund::liveFor($order) !== null) {
            return __('undelivered.refused.refund_open');
        }

        $limit = $this->limit->attempts();

        if (OrderRedelivery::currentAttempt($order) >= $limit) {
            return __('undelivered.refused.attempts_used', ['limit' => $limit]);
        }

        if (($sku = $this->partnerUnitsBack($order)) !== null) {
            return __('undelivered.refused.partner_units_back', ['sku' => $sku]);
        }

        return null;
    }

    protected function check(Order $order): void
    {
        if (($refusal = $this->refusal($order)) !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }
}
