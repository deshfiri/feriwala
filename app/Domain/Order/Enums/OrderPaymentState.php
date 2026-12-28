<?php

namespace App\Domain\Order\Enums;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;

/**
 * Where an order's payment stands, in the words its account needs (§10.2).
 *
 * Read from the payment every time — an order keeps no payment status of its
 * own — and folded into the handful of situations a buyer acts on differently:
 * still to pay, being confirmed, paid, did not go through, or money that arrived
 * after the order had already closed and is waiting on a person.
 */
enum OrderPaymentState: string
{
    case Awaiting = 'awaiting';
    case Confirming = 'confirming';
    case Paid = 'paid';
    /** Cash on delivery, and the goods did not stay with the customer: nothing was sold, so nothing is owed (D55, D74). */
    case NothingToPay = 'nothing_to_pay';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Reconciliation = 'reconciliation';
    case Refunded = 'refunded';

    public static function of(?Payment $payment): ?self
    {
        return match ($payment?->status) {
            null => null,
            PaymentStatus::Draft, PaymentStatus::Initiated => self::Awaiting,
            PaymentStatus::Pending => self::Confirming,
            PaymentStatus::Paid => self::Paid,
            PaymentStatus::Failed => self::Failed,
            PaymentStatus::Cancelled => self::Cancelled,
            PaymentStatus::ReconciliationRequired => self::Reconciliation,
            PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded => self::Refunded,
        };
    }

    /**
     * Where this order's payment stands, counting a delivered cash-on-delivery
     * order as paid: the courier collected the cash at the door, so "awaiting
     * payment" would be wrong even though no gateway ever settled a payment. So is a
     * partly delivered one, once staff recorded that the customer kept some of it (D74).
     *
     * There is nothing to pay when the customer kept nothing of it (D74), and when the
     * delivery failed or the parcel came back whole (D55). Sent again (D56), the order
     * is on its way once more and awaits its payment as before.
     */
    public static function forOrder(Order $order): ?self
    {
        $state = self::of($order->payment);

        if (! in_array($state, [self::Awaiting, self::Confirming], true) || ! $order->isCashOnDelivery()) {
            return $state;
        }

        $kept = OrderDeliveryOutcome::unitsKept($order);

        return match (true) {
            $kept === 0, self::cameBack($order) => self::NothingToPay,
            $kept !== null, self::deliveredToCustomer($order) => self::Paid,
            default => $state,
        };
    }

    /**
     * Where the order's payment stands on Banij's own screens, for staff and the
     * Partner: a cash-on-delivery Storefront order is "Awaiting payment" until
     * the Partner's profit on it is credited, 24 hours after delivery, and only
     * then "Paid".
     *
     * An order paid online is "Paid" the moment its payment is verified: the
     * customer has paid, nothing is collected at the door, and the Partner's
     * profit follows on its own schedule. The customer's own papers and pages
     * (the invoice, the storefront's order page) keep {@see self::forOrder()}.
     */
    public static function withProfit(Order $order): ?self
    {
        $state = self::forOrder($order);

        if ($state === self::Paid
            && $order->source === OrderSource::Website
            && $order->isCashOnDelivery()
            && $order->storefrontProfit?->status->owesPartner() === true) {
            return self::Awaiting;
        }

        return $state;
    }

    /**
     * {@see self::withProfit()} as a SQL expression, over the same aliases as
     * {@see self::sql()}.
     *
     * @param  literal-string  $order
     * @param  literal-string  $payment
     * @return literal-string
     */
    public static function sqlWithProfit(string $order = 'o', string $payment = 'p'): string
    {
        $state = self::sql($order, $payment);

        // StorefrontProfitStatus::owing(), kept equal by its test.
        return <<<SQL
            CASE
                WHEN {$order}.source = 'website'
                    AND {$order}.payment_id IS NOT NULL
                    AND {$payment}.gateway IS NULL
                    AND ({$state}) = 'paid'
                    AND EXISTS (
                        SELECT 1 FROM partner_storefront_profits owed_profit
                        WHERE owed_profit.order_id = {$order}.id
                            AND owed_profit.status IN ('awaiting_facts', 'holding', 'blocked', 'review_required', 'failed')
                    )
                THEN 'awaiting'
                ELSE ({$state})
            END
        SQL;
    }

    /**
     * The same reading as {@see self::forOrder()}, as a SQL expression over an
     * `orders` row aliased `$order` left-joined to its `payments` row aliased
     * `$payment` — so a list can filter and count by it in the database.
     *
     * The aliases are the caller's own identifiers, never request input.
     *
     * @param  literal-string  $order
     * @param  literal-string  $payment
     * @return literal-string
     */
    public static function sql(string $order = 'o', string $payment = 'p'): string
    {
        // OrderDeliveryOutcome::unitsKept(), kept equal by its test: null while nobody has counted.
        $unitsKept = <<<SQL
            CASE WHEN {$order}.delivery_status = 'partially_delivered' THEN (
                SELECT COALESCE((
                    SELECT SUM(CAST(kept.units AS integer))
                    FROM jsonb_each_text(CASE WHEN jsonb_typeof(counted.kept_quantities) = 'object' THEN counted.kept_quantities END) AS kept(line, units)
                ), 0)
                FROM order_delivery_outcomes counted
                WHERE counted.order_id = {$order}.id
                    AND counted.outcome = 'partially_delivered'
                    AND counted.kept_quantities IS NOT NULL
                    AND counted.revision = (SELECT MAX(latest.revision) FROM order_delivery_outcomes latest WHERE latest.order_id = {$order}.id)
            ) END
        SQL;

        // self::cameBack(), kept equal by its test.
        $cameBack = <<<SQL
            {$order}.delivery_status IN ('failed_delivery', 'returned', 'refunded')
            OR ({$order}.delivery_status = 'return_requested' AND NOT EXISTS (
                SELECT 1 FROM order_delivery_status_history reached
                WHERE reached.order_id = {$order}.id AND reached.new_status IN ('delivered', 'partially_delivered')
            ))
        SQL;

        return <<<SQL
            CASE
                WHEN {$payment}.status IN ('draft', 'initiated', 'pending')
                    AND {$payment}.gateway IS NULL
                    AND {$order}.source = 'website'
                    AND (({$unitsKept}) = 0 OR {$cameBack})
                THEN 'nothing_to_pay'
                WHEN {$payment}.status IN ('draft', 'initiated', 'pending')
                    AND {$payment}.gateway IS NULL
                    AND {$order}.source = 'website'
                    AND ({$order}.delivery_status = 'delivered' OR {$order}.status IN ('delivered', 'completed') OR ({$unitsKept}) > 0)
                THEN 'paid'
            ELSE CASE {$payment}.status
                WHEN 'draft' THEN 'awaiting'
                WHEN 'initiated' THEN 'awaiting'
                WHEN 'pending' THEN 'confirming'
                WHEN 'paid' THEN 'paid'
                WHEN 'failed' THEN 'failed'
                WHEN 'cancelled' THEN 'cancelled'
                WHEN 'reconciliation_required' THEN 'reconciliation'
                WHEN 'refunded' THEN 'refunded'
                WHEN 'partially_refunded' THEN 'refunded'
            END END
        SQL;
    }

    /**
     * Whether the goods are not with the customer after going out: the delivery failed,
     * the parcel came back, or it is on its way back without ever having reached them.
     * One the customer received and asks to send back was paid for at the door, so it
     * counts only once it is back.
     */
    protected static function cameBack(Order $order): bool
    {
        return match ($order->delivery_status) {
            OrderDeliveryStatus::FailedDelivery, OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded => true,
            OrderDeliveryStatus::ReturnRequested => $order->deliveryStatusHistory()
                ->whereIn('new_status', [OrderDeliveryStatus::Delivered->value, OrderDeliveryStatus::PartiallyDelivered->value])
                ->doesntExist(),
            default => false,
        };
    }

    protected static function deliveredToCustomer(Order $order): bool
    {
        return $order->delivery_status === OrderDeliveryStatus::Delivered
            || in_array($order->status, [OrderStatus::Delivered, OrderStatus::Completed], true);
    }
}
