<?php

namespace App\Domain\Notification\Website;

use App\Domain\Notification\Enums\WebsiteNotificationEvent;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\PartnerOrderQuickView;
use App\Domain\Website\Models\Website;
use App\Domain\Website\WebsiteAddresses;
use App\Notifications\Website\WebsiteOrderUpdate;
use App\Support\Localization\Locale;
use App\Support\Localization\MobileNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Tell a website's customer their order moved (D42), by the channels the
 * shop switched on for that moment: email free, SMS paid by the shop owner
 * ({@see ChargeWebsiteSms}). Queued after the move commits, so the customer is
 * never told about a move that was rolled back.
 *
 * Once per order and moment: the SMS by its own unique dedupe key, the email
 * by a 30-day marker, so a retried job or a move announced twice sends
 * nothing more.
 */
class SendWebsiteOrderNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly int $orderId,
        public readonly string $event,
    ) {}

    public function handle(WebsiteNotificationSettings $settings, WebsiteAddresses $addresses, MobileNumber $mobiles): void
    {
        $event = WebsiteNotificationEvent::tryFrom($this->event);
        /** @var Order|null $order */
        $order = Order::query()->where('source', OrderSource::Website)->find($this->orderId);
        /** @var Website|null $website */
        $website = $order?->website_id === null ? null : Website::query()->find($order->website_id);

        if ($event === null || $order === null || $website === null || ! $website->status->acceptsSync()) {
            return;
        }

        $customer = $order->customer;
        $email = is_string($customer['email'] ?? null) && filter_var($customer['email'], FILTER_VALIDATE_EMAIL) ? $customer['email'] : null;
        $rawMobile = $customer['mobile'] ?? ($customer['phone'] ?? null);
        $mobile = is_string($rawMobile) && $rawMobile !== '' ? $mobiles->normalise($rawMobile) : null;

        $channels = [];

        if ($email !== null && $settings->wants($website, 'email', $event) && Cache::add('website-mail:'.$order->public_id.':'.$event->value, 1, now()->addDays(30))) {
            $channels[] = 'mail';
        }

        if ($mobile !== null && $settings->wants($website, 'sms', $event)) {
            $channels[] = 'sms';
        }

        if ($channels === []) {
            return;
        }

        $home = $addresses->home($website);
        $route = new AnonymousNotifiable;

        if ($email !== null) {
            $route->route('mail', $email);
        }

        if ($mobile !== null) {
            $route->route('sms', $mobile);
        }

        $route->notify(new WebsiteOrderUpdate(
            event: $event,
            shop: (string) $website->name,
            orderReference: (string) ($order->storefront_order_reference ?? $order->reference),
            orderPublicId: $order->public_id,
            customerName: is_string($customer['name'] ?? null) && $customer['name'] !== '' ? $customer['name'] : (string) __('messaging.website.customer'),
            trackingUrl: $home === null ? null : rtrim($home, '/').'/track',
            channels: $channels,
            businessAccountId: (int) $website->business_account_id,
            websiteId: (int) $website->id,
            language: Locale::default(),
            summary: self::summaryOf($order),
        ));
    }

    /**
     * What the email lists: the products, the charges, where it goes and how
     * it is paid — every figure the server's own, formatted, never worked out
     * in the template.
     *
     * @return array{lines: list<array{name: string, variant: string|null, quantity: int, total: string}>, totals: list<array{label: string, value: string, grand: bool}>, address: list<string>, payment: string}
     */
    public static function summaryOf(Order $order): array
    {
        $order->loadMissing('items');
        $totals = [['label' => 'subtotal', 'value' => $order->subtotal->format(), 'grand' => false]];

        if (! $order->discount->isZero()) {
            $totals[] = ['label' => 'discount', 'value' => '−'.$order->discount->format(), 'grand' => false];
        }

        $totals[] = ['label' => 'delivery', 'value' => $order->delivery->format(), 'grand' => false];
        $totals[] = ['label' => 'total', 'value' => $order->total->format(), 'grand' => true];

        return [
            'lines' => array_values($order->items->map(fn (OrderItem $item) => [
                'name' => (string) $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => (int) $item->quantity,
                'total' => $item->line_total->format(),
            ])->all()),
            'totals' => $totals,
            'address' => PartnerOrderQuickView::addressLines($order->shipping_address),
            'payment' => $order->isCashOnDelivery() ? 'cod' : 'online',
        ];
    }
}
