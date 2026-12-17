<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Data\HeldOrderCheck;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cancel an order left on hold, whatever its kind, through the same action the
 * order page uses for it — for the repair command (`orders:held`).
 *
 * It decides only which of the three applies, and moves nothing itself:
 *
 *   - a paid wholesale order → {@see CancelPaidWholesaleOrder::handleByStaff()},
 *     refunded to the business's wallet;
 *   - a storefront order → {@see CancelStoreOrder}; one already paid goes to
 *     Refund pending, for staff to decide as always;
 *   - an unpaid wholesale order → {@see CancelUnpaidOrder}.
 *
 * Each is idempotent, so running it again for the same order changes nothing.
 */
class CancelHeldOrder
{
    public function __construct(
        protected CancelPaidWholesaleOrder $paid,
        protected CancelUnpaidOrder $unpaid,
        protected CancelStoreOrder $store,
        protected GiveBackOrderStock $stock,
        protected RefundableAmount $refundable,
        protected WholesaleOrderPayments $wholesalePayments,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * Orders standing on hold, and paid wholesale orders that read Cancelled
     * because their parcel was, while their money never went back.
     *
     * @return Builder<Order>
     */
    public static function stuck(): Builder
    {
        return Order::query()->where(fn (Builder $query) => $query
            ->where('stage', OrderStage::OnHold->value)
            ->orWhere('status', OrderStatus::OnHold->value)
            ->orWhere(fn (Builder $cancelled) => $cancelled
                ->where('source', OrderSource::ErpWholesale->value)
                ->where('stage', OrderStage::Cancelled->value)
                ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Stored->value])));
    }

    /** What cancelling it would do, and what is in the way. Reads only. */
    public function check(Order $order): HeldOrderCheck
    {
        $payment = $order->payment;
        $storefront = $order->source === OrderSource::Website;
        $settled = $payment?->status->isSettled() === true || (! $storefront && $payment?->status === PaymentStatus::Refunded);

        $blocker = match (true) {
            $storefront => match (true) {
                CancelStoreOrder::heldOverPartnerPayment($order) => __('store_orders.refused.held_partner_payment'),
                OrderRevisionEligibility::hasLiveCourierBooking($order) => __('orders.wholesale_cancel.courier_booked'),
                default => null,
            },
            $order->source !== OrderSource::ErpWholesale => __($order->source === OrderSource::Exchange ? 'orders.refused.exchange_from_case' : 'orders.refused.no_payment_record'),
            $settled => $this->paid->blockerForStaff($order),
            $payment === null => __('orders.refused.no_payment_record'),
            $payment->status === PaymentStatus::Pending => __('orders.refused.payment_in_flight'),
            default => null,
        };

        return new HeldOrderCheck(
            blocker: is_string($blocker) ? $blocker : null,
            refund: match (true) {
                ! $settled || $payment->isPartnerOwned() => null,
                // Everything it holds, across its first payment and every later change's (D71).
                // Null where nobody paid: an order from before D34 could come to nothing.
                $order->source === OrderSource::ErpWholesale => $this->wholesaleRefund($order),
                default => $this->refundable->handle($payment),
            },
            refundByStaff: $storefront,
            units: $this->stock->unitsHeld($order),
        );
    }

    protected function wholesaleRefund(Order $order): ?Money
    {
        $money = $this->wholesalePayments->money($order);

        return $money->paid->isZero() ? null : $money->held();
    }

    /**
     * @param  User|null  $actor  null when the repair command runs on the owner's approval
     * @return bool whether this call cancelled it
     *
     * @throws OrderRefused
     * @throws StoreOrderRefused
     * @throws LockTimeout
     */
    public function handle(Order $order, ?User $actor, string $reason): bool
    {
        $blocker = $this->check($order)->blocker;

        if ($blocker !== null) {
            throw new OrderRefused($blocker, 'order');
        }

        if ($order->source === OrderSource::Website) {
            [, $cancelled] = $this->store->handle($order, $actor, $reason);
        } elseif ($order->payment?->status->isSettled() === true || $order->payment?->status === PaymentStatus::Refunded) {
            [, $cancelled] = $this->paid->handleByStaff($order, $actor, $reason);
        } else {
            $before = $order->status;
            $cancelled = $this->unpaid->handle($order, UnpaidOrderCancellation::ByStaff, $actor, $reason);

            if ($cancelled) {
                $this->audit->handle(new AuditEntry(
                    action: 'order.cancelled_unpaid',
                    actorId: $actor?->id,
                    auditableType: Order::class,
                    auditableId: $order->id,
                    before: ['reference' => $order->reference, 'status' => $before->value],
                    after: ['reference' => $order->reference, 'status' => $order->status->value],
                    reason: $reason,
                    accountId: $order->business_account_id,
                    module: 'order',
                    isSensitive: true,
                ));
            }
        }

        return $cancelled;
    }
}
