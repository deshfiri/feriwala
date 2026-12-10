<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\DeliveryAttemptLimit;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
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
     * Why this order cannot be sent again right now, or null when it can.
     */
    public function refusal(Order $order): ?string
    {
        if ($order->delivery_status !== OrderDeliveryStatus::FailedDelivery || $this->settlement->wasDelivered($order)) {
            return __('undelivered.refused.not_failed');
        }

        if (OrderUndeliveredRefund::liveFor($order) !== null) {
            return __('undelivered.refused.refund_open');
        }

        $limit = $this->limit->attempts();

        if (OrderRedelivery::currentAttempt($order) >= $limit) {
            return __('undelivered.refused.attempts_used', ['limit' => $limit]);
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
