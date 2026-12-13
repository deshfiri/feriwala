<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontCancellationReason;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\OrderHolds;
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
 * - **Stock is released once**, from the reservation the order still holds. It is
 *   a stock movement, not a refund.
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

    /**
     * Where a Partner may still cancel their own order: pending or confirmed.
     * Processing and later need staff.
     *
     * @var list<OrderStatus>
     */
    private const PARTNER_UNTIL_CONFIRMED = [...self::PENDING, OrderStatus::Confirmed, OrderStatus::Paid];

    public const STOREFRONT_REASON = 'Cancelled by the customer on the storefront.';

    public function __construct(
        protected StockReservations $reservations,
        protected DatabaseManager $database,
        protected SettleStorefrontProfit $storefrontProfit,
        protected OrderHolds $holds,
    ) {}

    /**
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
    ): array {
        $reason = trim($reason);

        if ($reason === '') {
            throw StoreOrderRefused::reasonRequired();
        }

        return $this->database->transaction(function () use ($order, $actor, $reason, $asPartner, $source) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::Website) {
                throw StoreOrderRefused::notStoreOrder();
            }

            // A cancelled order earns nothing: its profit follows once this commits.
            $this->storefrontProfit->syncAfterCommit($locked);

            // Already cancelled, or already on its way to a refund: the repeat is answered.
            if (in_array($locked->status, [OrderStatus::Cancelled, OrderStatus::RefundPending], true)) {
                return [$locked, false];
            }

            $pending = in_array($locked->status, self::PENDING, true);

            // Waiting for fraud protection's review: not worked on yet (D47). An
            // order held over money or stock is not cancelled here.
            $held = $this->holds->isHeld($locked);

            if (! $pending && ! $held && ! in_array($locked->status, self::BEFORE_DISPATCH, true)) {
                throw StoreOrderRefused::cannotCancelNow();
            }

            if ($asPartner && ! self::partnerMayCancel($locked->status)) {
                throw StoreOrderRefused::cannotCancelNow();
            }

            $payment = $locked->payment()->lockForUpdate()->first();
            $paid = $payment !== null && $payment->status->isSettled();

            $this->releaseStock($locked, $reason);

            if ($payment !== null && ! $paid && $payment->canTransitionTo(PaymentStatus::Cancelled)) {
                $payment->transitionTo(PaymentStatus::Cancelled);
                $payment->forceFill(['cancelled_at' => CarbonImmutable::now()])->save();
            }

            $locked->forceFill([
                'cancelled_at' => CarbonImmutable::now(),
                'cancellation_reason' => $reason,
            ]);

            $locked->moveTo(
                $paid ? OrderStatus::RefundPending : OrderStatus::Cancelled,
                new StatusChange(
                    actorId: $actor?->id,
                    reason: $reason,
                    publicNote: $paid ? 'store_orders.notes.cancelled_refund' : 'store_orders.notes.cancelled',
                ),
                $source,
            );

            if ($held) {
                $this->holds->close($locked, RiskHoldState::Rejected, $actor, $reason);
            }

            return [$locked, true];
        });
    }

    /**
     * Whether a Partner may cancel an order standing at `$status` themselves:
     * while it is pending or confirmed.
     */
    public static function partnerMayCancel(OrderStatus $status): bool
    {
        return in_array($status, self::PARTNER_UNTIL_CONFIRMED, true);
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

    /**
     * Give back what each line still holds — once. A reservation that has
     * already ended (released, expired or committed) is left exactly as it is.
     */
    protected function releaseStock(Order $order, string $reason): void
    {
        foreach ($order->items()->with('stockReservation')->get() as $item) {
            $reservation = $item->stockReservation;

            if ($reservation === null || $reservation->status !== StockReservationStatus::Active) {
                continue;
            }

            try {
                $this->reservations->release($reservation, $order->reference.': '.$reason);
            } catch (InventoryRefused) {
                // Ended another way under its own lock since it was read.
            }
        }

        // Stock set aside again for a Partner-gateway order after its first reservation
        // lapsed is held by a reservation the line does not point at (D36).
        $replacements = StockReservation::query()
            ->whereIn('id', OrderHoldReservation::query()
                ->whereIn('order_item_id', $order->items()->select('id'))
                ->select('stock_reservation_id'))
            ->where('status', StockReservationStatus::Active->value)
            ->get();

        foreach ($replacements as $reservation) {
            try {
                $this->reservations->release($reservation, $order->reference.': '.$reason);
            } catch (InventoryRefused) {
                // Ended another way under its own lock since it was read.
            }
        }
    }
}
