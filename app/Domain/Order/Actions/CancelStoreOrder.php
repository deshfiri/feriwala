<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Courier\Actions\EndCourierBooking;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontCancellationReason;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\OrderHolds;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Cancel a Store Order that has not left the warehouse (D34).
 *
 * Cancellation is an exception to the sequence, with its own rules:
 *
 * - **Before dispatch only.** A dispatched order is never cancelled here; it
 *   follows the return, failed-delivery and return-to-origin flows, and its stock
 *   comes back only through an accepted return.
 * - **A reason, always**, with who and when on the order's history.
 * - **First the parcel, then the order** (2026-12-17). Nothing is cancelled while
 *   a courier holds its parcel, which could still be delivered and its cash
 *   collected. Only staff can cancel a parcel ({@see EndCourierBooking}), so from
 *   then on the Partner and the customer ask them.
 * - **Stock goes back once** ({@see GiveBackOrderStock}): what is still reserved
 *   is released, and Banij's own units a confirmed order had moved into
 *   processing return to sale. It is a stock movement, not a refund.
 * - **An order on hold** — held by staff, or because its stock could not be
 *   committed — is cancelled by staff like any other before dispatch.
 * - **Money is its own lifecycle.** An unpaid payment attempt is closed; one that
 *   has already settled sends the order to Refund pending, where the existing
 *   refund process takes over — this never refunds anything itself.
 * - **A Partner may cancel until the order is confirmed** (D34, amended
 *   2026-12-13): while it is pending or confirmed. Once it moves into
 *   processing, cancelling needs staff.
 * - **The customer may cancel on the storefront until dispatch** (see
 *   {@see byStorefront()}), the same way and with the same stock and money rules.
 */
class CancelStoreOrder
{
    /** @var list<OrderStatus> */
    private const PENDING = [OrderStatus::New, OrderStatus::PendingConfirmation, OrderStatus::CustomerVerificationPending, OrderStatus::PaymentPending];

    /** @var list<OrderStatus> */
    private const BEFORE_DISPATCH = [
        OrderStatus::Confirmed, OrderStatus::Paid, OrderStatus::Processing, OrderStatus::StockReserved,
        OrderStatus::ReadyForFulfillment, OrderStatus::Packing, OrderStatus::ReadyForPickup,
    ];

    /** Steps of the work on it that staff may still end, by way of a hold. @var list<OrderStatus> */
    private const ENDED_FROM_HOLD = [OrderStatus::Picking, OrderStatus::CourierAssigned];

    /**
     * Where a Partner may still cancel their own order: pending or confirmed.
     * Processing and later need staff.
     *
     * @var list<OrderStatus>
     */
    private const PARTNER_UNTIL_CONFIRMED = [...self::PENDING, OrderStatus::Confirmed, OrderStatus::Paid];

    /** Where a cancelled storefront order can stand: one paid for is refunded (D75). */
    public const CANCELLED = [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded];

    public const STOREFRONT_REASON = 'Cancelled by the customer on the storefront.';

    public function __construct(
        protected GiveBackOrderStock $stock,
        protected DatabaseManager $database,
        protected SettleStorefrontProfit $storefrontProfit,
        protected OrderHolds $holds,
        protected RequestCancelledOrderRefund $refunds,
    ) {}

    /**
     * @param  bool  $withCourier  the courier still has the goods: they are counted in when their parcel is back
     * @return array{0: Order, 1: bool} the order, and whether this call cancelled it
     *
     * @throws StoreOrderRefused
     */
    public function handle(
        Order $order,
        ?User $actor,
        string $reason,
        bool $asPartner = false,
        OrderStatusChangeSource $source = OrderStatusChangeSource::Staff,
        bool $withCourier = false,
    ): array {
        $reason = trim($reason);

        if ($reason === '') {
            throw StoreOrderRefused::reasonRequired();
        }

        return $this->database->transaction(function () use ($order, $actor, $reason, $asPartner, $source, $withCourier) {
            // Its vendor orders before itself, as whatever moves one of them locks them.
            SupplierFulfilmentCommitment::lockOfOrder($order);

            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::Website) {
                throw StoreOrderRefused::notStoreOrder();
            }

            // A cancelled order earns nothing: its profit follows once this commits.
            $this->storefrontProfit->syncAfterCommit($locked);

            // Already cancelled, on its way to a refund or refunded since: the repeat is answered.
            if (in_array($locked->status, self::CANCELLED, true)) {
                return [$locked, false];
            }

            $byStaff = ! $asPartner && $source === OrderStatusChangeSource::Staff;
            $pending = in_array($locked->status, self::PENDING, true);

            // Waiting for fraud protection's review: not worked on yet (D47).
            $held = $this->holds->isHeld($locked);
            $onHold = ! $held && $locked->status === OrderStatus::OnHold;

            // Any other hold is staff's to end, by letting it go on or by
            // cancelling it (found 2026-12-16: it could only be let go on).
            if ($onHold) {
                $this->assertHoldMayBeCancelled($locked, $source);
            } elseif (! $pending && ! $held && ! in_array($locked->status, self::cancellableFrom($byStaff), true)) {
                throw StoreOrderRefused::cannotCancelNow();
            }

            if ($asPartner && ! self::partnerMayCancel($locked->status)) {
                throw StoreOrderRefused::cannotCancelNow();
            }

            if ($byStaff ? OrderRevisionEligibility::hasLiveCourierBooking($locked) : OrderRevisionEligibility::wasEverBooked($locked)) {
                throw StoreOrderRefused::courierHoldsParcel($byStaff);
            }

            $payment = $locked->payment()->lockForUpdate()->first();
            $paid = $payment !== null && $payment->status->isSettled();

            $this->stock->handle($locked, $actor, $reason, withCourier: $withCourier);

            if ($payment !== null && ! $paid && $payment->canTransitionTo(PaymentStatus::Cancelled)) {
                $payment->transitionTo(PaymentStatus::Cancelled);
                $payment->forceFill(['cancelled_at' => CarbonImmutable::now()])->save();
            }

            $locked->forceFill([
                'cancelled_at' => CarbonImmutable::now(),
                'cancellation_reason' => $reason,
            ]);

            $ends = $paid ? OrderStatus::RefundPending : OrderStatus::Cancelled;

            // Being picked, or given to a courier: ended by way of On hold, as any order is.
            if (! $locked->canTransitionTo($ends) && $locked->canTransitionTo(OrderStatus::OnHold)) {
                $locked->forceFill([
                    'held_at' => CarbonImmutable::now(), 'hold_reason' => $reason,
                    // Where it stopped, as every hold keeps it: for a cancellation taken back.
                    'hold_resume' => ['track' => 'status', 'value' => $locked->status->value],
                ]);
                $locked->moveTo(OrderStatus::OnHold, new StatusChange(actorId: $actor?->id, reason: $reason), $source);
            }

            $locked->moveTo(
                $ends,
                new StatusChange(
                    actorId: $actor?->id,
                    reason: $reason,
                    publicNote: $paid ? 'store_orders.notes.cancelled_refund' : 'store_orders.notes.cancelled',
                ),
                $source,
            );

            // Told it will be refunded, so it is: opened for staff to decide and give back (D75).
            if ($paid) {
                $this->refunds->handle($locked, $actor, $reason);
            }

            if ($held) {
                $this->holds->close($locked, RiskHoldState::Rejected, $actor, $reason);
            }

            return [$locked, true];
        });
    }

    /**
     * A held order is cancelled by staff only, and never one whose customer paid
     * the Partner's own gateway: Banij cannot give that money back, so it waits
     * for the Partner's refund (D36, "At the deadline").
     *
     * @throws StoreOrderRefused
     */
    protected function assertHoldMayBeCancelled(Order $order, OrderStatusChangeSource $source): void
    {
        if ($source !== OrderStatusChangeSource::Staff) {
            throw StoreOrderRefused::cannotCancelNow();
        }

        if (self::heldOverPartnerPayment($order)) {
            throw new StoreOrderRefused(__('store_orders.refused.held_partner_payment'));
        }
    }

    /** On hold with the customer's money already at the Partner's own gateway (D36). */
    public static function heldOverPartnerPayment(Order $order): bool
    {
        return $order->payment?->isPartnerOwned() === true && $order->payment->status->isSettled();
    }

    /**
     * Whether a Partner may cancel an order standing at `$status` themselves:
     * while it is pending or confirmed.
     */
    public static function partnerMayCancel(OrderStatus $status): bool
    {
        return in_array($status, self::PARTNER_UNTIL_CONFIRMED, true);
    }

    /** The same, for an order: not once its parcel is booked, which only staff can undo. */
    public static function mayBeCancelledByPartner(Order $order): bool
    {
        return self::partnerMayCancel($order->status) && ! OrderRevisionEligibility::wasEverBooked($order);
    }

    /** @return list<OrderStatus> the steps before dispatch it may be cancelled from */
    protected static function cancellableFrom(bool $byStaff): array
    {
        return $byStaff ? [...self::BEFORE_DISPATCH, ...self::ENDED_FROM_HOLD] : self::BEFORE_DISPATCH;
    }

    /**
     * The customer cancelling on the storefront (storefront API
     * `POST orders/{order}/cancellation`): the same rules, any time before
     * dispatch. A paid order goes to Refund pending, never refunded here.
     *
     * @return array{0: Order, 1: bool} the order, and whether this call cancelled it
     *
     * @throws StoreOrderRefused
     */
    public function byStorefront(Order $order, ?StorefrontCancellationReason $why = null): array
    {
        $reason = $why === null ? self::STOREFRONT_REASON : self::STOREFRONT_REASON.' '.$why->sentence();

        return $this->handle($order, null, $reason, false, OrderStatusChangeSource::Storefront);
    }
}
