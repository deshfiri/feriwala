<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Data\ExchangeSplit;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\ReturnChargeKind;
use App\Domain\Order\Enums\ReturnRefundState;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\ReturnCharge;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;

/**
 * Staff decide, when they review an exchange, who pays its replacement's
 * delivery: the customer, the Partner or Banij (D35, amended 2027-01-16).
 *
 * What the customer pays and is owed back is worked out again from the same
 * figures, by {@see ExchangeSplit}. Only while nothing has moved: once the
 * delivery has been charged at settlement, or the customer has paid or been
 * refunded, the attribution is corrected through "Change responsibility"
 * instead, which reverses and re-posts charges as the ledger requires.
 *
 * What the customer pays online always follows (D35, amended 2027-01-16): a
 * payment link made for what they owed before is closed, so the next one is
 * made for what they owe now; and while their payment is with the gateway
 * waiting for its answer, nothing is changed at all.
 */
class ChangeExchangeDeliveryBearer
{
    public const MINIMUM_REASON = 10;

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ExchangePayments $payments,
    ) {}

    /**
     * @throws ReturnRefused
     * @throws AuthorizationException
     */
    public function handle(User $actor, OrderReturn $return, ExchangeDeliveryBearer $to, string $reason): OrderReturn
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::Exchange, PermissionAction::Review))) {
            throw new AuthorizationException('This account may not decide who pays an exchange delivery.');
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < self::MINIMUM_REASON) {
            throw ReturnRefused::responsibilityNeedsAReason();
        }

        $before = null;

        try {
            $changed = $this->payments->underSettlementLocks($return, function () use ($return, $to, &$before): OrderReturn {
                return $this->change($return, $to, $before);
            });
        } catch (LockTimeout) {
            // A settlement holds the payment: it is with the gateway right now.
            throw ReturnRefused::exchangePaymentInFlight();
        }

        $return->setRawAttributes($changed->getAttributes(), sync: true);

        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_delivery_bearer_changed',
            actorId: $actor->id,
            auditableType: OrderReturn::class,
            auditableId: $changed->id,
            before: ['exchange_delivery_bearer' => $before?->value],
            after: ['exchange_delivery_bearer' => $to->value, 'reference' => $changed->reference],
            reason: $reason,
        ));

        return $changed;
    }

    /**
     * @throws ReturnRefused
     */
    protected function change(OrderReturn $return, ExchangeDeliveryBearer $to, ?ExchangeDeliveryBearer &$before): OrderReturn
    {
        return $this->database->transaction(function () use ($return, $to, &$before) {
            /** @var OrderReturn $locked */
            $locked = OrderReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->isExchange() && $this->payments->inFlight($locked)) {
                throw ReturnRefused::exchangePaymentInFlight();
            }

            if (! $locked->isExchange() || ! self::stillOpen($locked)) {
                throw ReturnRefused::deliveryBearerLocked();
            }

            if ($locked->exchange_delivery_bearer === $to) {
                return $locked;
            }

            $before = $locked->exchange_delivery_bearer;
            $zero = Money::zero($locked->exchange_delivery_charge?->currency);
            $delivery = $locked->exchange_delivery_charge ?? $zero;
            $additional = $locked->exchange_additional_due ?? $zero;
            $customerDue = $locked->exchange_customer_due ?? $additional;
            $refund = $locked->exchange_refund_due ?? $zero;

            // The refund before a customer's delivery was taken off it, if one was.
            $original = $before === ExchangeDeliveryBearer::Customer
                ? $refund->plus($additional->plus($delivery)->minus($customerDue))
                : $refund;

            $split = ExchangeSplit::from($additional, $original, $delivery, $to);

            $locked->forceFill([
                'exchange_delivery_bearer' => $to,
                'exchange_customer_due' => $split->customerDue,
                'exchange_refund_due' => $split->refundDue,
                'exchange_difference_state' => match (true) {
                    $split->customerDue->isPositive() => 'collection_pending',
                    $split->refundDue->isPositive() => 'refund_due',
                    default => 'not_applicable',
                },
                'exchange_payment_method' => $split->customerDue->isPositive()
                    ? ($locked->exchange_payment_method ?? ExchangePaymentMethod::Cod)
                    : null,
            ])->save();

            // A link made for what the customer owed before is closed: the next one
            // is made for what they owe now, and nobody pays the old amount.
            $this->payments->closeOpen($locked, $locked->exchange_payment_method === ExchangePaymentMethod::Online
                ? $this->payments->fitting($locked, $split->customerDue)
                : null);

            return $locked;
        });
    }

    /**
     * Whether who pays the delivery may still be decided here: nothing charged
     * for it yet, and the customer has neither paid — not even online, for an
     * amount the case did not mark collected — nor been refunded.
     */
    public static function stillOpen(OrderReturn $case): bool
    {
        if ($case->exchange_difference_state === 'collected'
            || in_array($case->refund_state, [ReturnRefundState::Pending, ReturnRefundState::Completed, ReturnRefundState::ManualReview], true)
            || app(ExchangePayments::class)->hasReceived($case)) {
            return false;
        }

        return ! ReturnCharge::query()
            ->where('order_return_id', $case->id)
            ->where('kind', ReturnChargeKind::ExchangeDelivery->value)
            ->where('entry_type', ReturnCharge::CHARGE)
            ->exists();
    }
}
