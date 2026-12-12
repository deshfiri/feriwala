<?php

namespace App\Domain\Order\Actions;

use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\PaymentLinkTokens;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Notification\Website\SendWebsiteOrderNotification;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Notifications\Website\OrderPaymentRequest;
use App\Support\Localization\Locale;
use App\Support\Localization\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Notifications\AnonymousNotifiable;

/**
 * The link a customer pays an online order from, when the Partner took the
 * order for them (D68).
 *
 * A fresh `/pay/{token}` link each time ({@see PaymentLinkTokens}): it lasts
 * until the order's payment window closes, and only its hash is kept, so a
 * link cannot be read back — the Partner is handed the new one to copy. Sent
 * by SMS and/or email as the Partner asks, once a minute at most and a few
 * times per order, so a customer is never flooded and the shop never pays for
 * a burst of texts.
 *
 * Only while the order waits for its payment: paid, cancelled or past its
 * time, there is nothing to pay.
 */
class SendOrderPaymentLink
{
    /** Seconds between two sends of the link for one order. */
    public const RESEND_SECONDS = 60;

    /** Sends per order, the first included. */
    public const MAX_SENDS = 6;

    public function __construct(
        protected PaymentLinkTokens $tokens,
        protected MobileNumber $mobiles,
        protected SmsEventSwitch $smsEvents,
        protected RecordAuditLog $audit,
        protected Cache $cache,
    ) {}

    /**
     * @param  bool  $bySms  text the link to the customer's mobile
     * @param  bool  $byEmail  email it, when the order has an email address
     * @return array{url: string, expires_at: CarbonImmutable, sent: list<string>}
     *
     * @throws StoreOrderRefused when the order is not waiting for an online payment
     * @throws ResendTooSoon when the link was sent moments ago, or as often as it may be
     */
    public function handle(Order $order, bool $bySms, bool $byEmail, ?User $actor = null): array
    {
        $payment = $this->openPayment($order);
        $channels = $this->channels($order, $bySms, $byEmail);

        if ($channels !== []) {
            if ($this->sendsUsed($order) >= self::MAX_SENDS) {
                throw new ResendTooSoon(__('store_orders.paying.sends_exhausted'));
            }

            if (! $this->cache->add($this->cooldownKey($order), CarbonImmutable::now()->getTimestamp(), self::RESEND_SECONDS)) {
                $sentAt = (int) $this->cache->get($this->cooldownKey($order), CarbonImmutable::now()->getTimestamp());

                throw ResendTooSoon::wait(max(1, self::RESEND_SECONDS - (CarbonImmutable::now()->getTimestamp() - $sentAt)));
            }
        }

        /** @var CarbonImmutable $closes */
        $closes = $payment->expires_at;
        $link = $this->tokens->issue($order, $payment, $closes);

        if ($channels !== []) {
            $this->cache->put($this->sendsKey($order), $this->sendsUsed($order) + 1, $closes->addDay());
            $this->send($order, $payment, $link['url'], $link['expires_at'], $channels, (string) $link['record']->getKey());

            $this->audit->handle(new AuditEntry(
                action: 'order.payment_link_sent',
                actorId: $actor?->id,
                auditableType: Order::class,
                auditableId: $order->id,
                after: ['channels' => $channels, 'expires_at' => $link['expires_at']->toIso8601String()],
                accountId: $order->business_account_id,
                module: 'order',
            ));
        }

        return ['url' => $link['url'], 'expires_at' => $link['expires_at'], 'sent' => $channels];
    }

    /**
     * Whether a link can be had for this order now — what the order page asks
     * before offering one.
     */
    public function canSend(Order $order): bool
    {
        try {
            $this->openPayment($order);

            return true;
        } catch (StoreOrderRefused) {
            return false;
        }
    }

    public function sendsUsed(Order $order): int
    {
        return (int) $this->cache->get($this->sendsKey($order), 0);
    }

    /**
     * The order's payment, while it can still be paid from a link.
     *
     * @throws StoreOrderRefused
     */
    protected function openPayment(Order $order): Payment
    {
        $order->loadMissing('payment');
        $payment = $order->payment;

        if ($order->website_id === null
            || $order->status !== OrderStatus::PaymentPending
            || ! $payment instanceof Payment
            || $payment->gateway === null
            || ! in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true)
            || $payment->expires_at === null
            || ! $payment->expires_at->isFuture()) {
            throw StoreOrderRefused::notAwaitingPayment();
        }

        return $payment;
    }

    /**
     * The ways the customer can be reached, of those asked for. SMS only while
     * its switch under Admin → SMS is on.
     *
     * @return list<string>
     *
     * @throws StoreOrderRefused when something was asked for and nothing can be sent
     */
    protected function channels(Order $order, bool $bySms, bool $byEmail): array
    {
        $channels = [];

        if ($byEmail && $this->email($order) !== null) {
            $channels[] = 'mail';
        }

        if ($bySms && $this->mobile($order) !== null && $this->smsEvents->isEnabledFor(SmsEvent::WebsitePaymentLink->value)) {
            $channels[] = 'sms';
        }

        if ($channels === [] && ($bySms || $byEmail)) {
            throw StoreOrderRefused::noWayToSendLink();
        }

        return $channels;
    }

    /**
     * @param  list<string>  $channels
     */
    protected function send(Order $order, Payment $payment, string $url, CarbonImmutable $expiresAt, array $channels, string $linkId): void
    {
        $order->loadMissing('website');
        $website = $order->website;
        $route = new AnonymousNotifiable;

        if (in_array('mail', $channels, true)) {
            $route->route('mail', $this->email($order));
        }

        if (in_array('sms', $channels, true)) {
            $route->route('sms', $this->mobile($order));
        }

        $name = $order->customer['name'] ?? null;

        $route->notify(new OrderPaymentRequest(
            shop: (string) $website?->name,
            orderReference: (string) ($order->storefront_order_reference ?? $order->reference),
            customerName: is_string($name) && $name !== '' ? $name : (string) __('messaging.website.customer'),
            amount: $payment->amount->format(),
            deadline: $expiresAt->setTimezone((string) config('app.timezone'))->format('j M Y, g:i A'),
            url: $url,
            channels: $channels,
            businessAccountId: (int) $website?->business_account_id,
            websiteId: (int) $order->website_id,
            dedupeKey: 'payment-link:'.$order->public_id.':'.$linkId,
            language: Locale::default(),
            summary: SendWebsiteOrderNotification::summaryOf($order),
        ));
    }

    protected function email(Order $order): ?string
    {
        $email = $order->customer['email'] ?? null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    protected function mobile(Order $order): ?string
    {
        $mobile = $order->customer['mobile'] ?? null;

        return is_string($mobile) && $mobile !== '' ? $this->mobiles->normalise($mobile) : null;
    }

    protected function cooldownKey(Order $order): string
    {
        return 'order-payment-link:cooldown:'.$order->public_id;
    }

    protected function sendsKey(Order $order): string
    {
        return 'order-payment-link:sends:'.$order->public_id;
    }
}
