<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Actions\PublishWebsiteEvent;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Models\Website;

/**
 * Tell a storefront its order's online payment moved (D41, contract §7.1).
 *
 * `payment.pending`, `payment.confirmed`, `payment.failed`,
 * `payment.cancelled`, `payment.expired`, `payment.refunded` and
 * `payment.partially_refunded` — additive to v1, which storefronts are bound
 * to tolerate (§8). Written through the website's webhook outbox in the
 * transaction that moved the payment, sent after it commits, retried with
 * backoff and dead-lettered like every other delivery.
 *
 * A hint, never the payment: the storefront reads the order back through its
 * signed API before it shows a customer "paid". The order's own move is told
 * by `order.status_changed`; the `order` block here names the order only — a
 * status read mid-transaction could be one step behind, and deliveries are
 * unordered, so it is not carried.
 */
class AnnounceWebsitePayment
{
    public function __construct(protected PublishWebsiteEvent $events) {}

    public function handle(Payment $payment): void
    {
        $event = self::eventFor($payment);

        // A cash-on-delivery payment names no gateway and is not an online
        // payment: its order's moves are told by `order.status_changed` alone.
        if ($event === null || $payment->gateway === null) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->where('payment_id', $payment->id)
            ->where('source', OrderSource::Website)
            ->whereNotNull('website_id')
            ->first();

        if ($order === null) {
            return;
        }

        /** @var Website|null $website */
        $website = Website::query()->withManualChannel()->find($order->website_id);

        if ($website === null) {
            return;
        }

        $this->events->handle($website, $event, [
            'order_id' => $order->public_id,
            'payment_id' => $payment->public_id,
            'payment_method' => 'online',
            'payment_status' => $payment->status->value,
            'gateway' => $payment->gateway,
            'amount' => $payment->amount->toDecimal(),
            'currency' => $payment->amount->currency->value,
            'order' => [
                'id' => $order->public_id,
                'reference' => $order->reference,
                'storefront_order_reference' => $order->storefront_order_reference,
            ],
        ], 'payment', $payment->id);
    }

    /**
     * The event a payment's present status is, or null for one the storefront
     * is not told about (a draft, or one waiting on a person to reconcile).
     */
    public static function eventFor(Payment $payment): ?WebhookEvent
    {
        return match ($payment->status) {
            // Opening the checkout is the storefront's own act: it is told when the
            // gateway hands the payment back for confirmation, not before.
            PaymentStatus::Pending => WebhookEvent::PaymentPending,
            PaymentStatus::Paid => WebhookEvent::PaymentConfirmed,
            PaymentStatus::Failed => WebhookEvent::PaymentFailed,
            // A cancellation by the clock is an expiry; by a person or the gateway, a cancellation.
            PaymentStatus::Cancelled => $payment->expires_at !== null && ! $payment->expires_at->isFuture()
                ? WebhookEvent::PaymentExpired
                : WebhookEvent::PaymentCancelled,
            PaymentStatus::Refunded => WebhookEvent::PaymentRefunded,
            PaymentStatus::PartiallyRefunded => WebhookEvent::PaymentPartiallyRefunded,
            default => null,
        };
    }
}
