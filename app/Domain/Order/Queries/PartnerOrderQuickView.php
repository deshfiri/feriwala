<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\ExternalStore\ExternalOrderStatusDisplay;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\ExternalStore\Models\ExternalOrderItem;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Models\User;

/**
 * One order at a glance, for the "View" drawer on a business's order list —
 * the same shape whichever kind it is (a store order, a wholesale purchase or
 * an external store's order), so the drawer draws them all alike.
 *
 * Every figure is the server's own; nothing is added up in the drawer. The
 * caller has already found the order through the reader's own account.
 */
class PartnerOrderQuickView
{
    /**
     * A store order or a wholesale purchase: an order Banij keeps.
     *
     * @param  array<string, mixed>|null  $editor  {@see PartnerOrderEditor}: a store order's, or a wholesale order's own
     * @return array<string, mixed>
     */
    public function order(Order $order, ?array $editor = null): array
    {
        $order->loadMissing(['items.product:id,public_id,deleted_at', 'items.product.media', 'payment', 'website:id,public_id,name']);
        $media = app(ProductMediaStore::class);

        $store = in_array($order->source, [OrderSource::Website, OrderSource::Exchange], true);
        $payment = OrderPaymentState::withProfit($order)?->value;
        $platformFee = $order->platformFeeLine();

        return [
            'id' => $order->public_id,
            'kind' => $store ? 'website' : 'wholesale',
            'kind_label' => __('orders.unified.sources.'.($store ? 'website' : 'wholesale')),
            'number' => $order->reference,
            'secondary_number' => $order->storefront_order_reference,
            'store' => $order->website?->name,
            'stage' => ['label' => $order->stage->label(), 'tone' => $order->stage->tone()],
            // The exact status beneath the stage, as the admin list shows it.
            'status_detail' => $order->status->label(),
            'placed_at' => $order->placed_at->toIso8601String(),
            // A wholesale order's customer is whoever its parcel goes to, as the
            // delivery address names them; a storefront order's, its customer.
            'customer' => [
                'name' => ($store ? null : self::filled($order->shipping_address['contact_name'] ?? null))
                    ?? $order->customer['name'] ?? $order->customer['contact_name'] ?? null,
                'phone' => ($store ? null : self::filled($order->shipping_address['contact_mobile'] ?? null))
                    ?? $order->customer['mobile'] ?? $order->customer['phone'] ?? null,
                'email' => $order->customer['email'] ?? null,
            ],
            'address' => self::addressLines($order->shipping_address),
            'note' => $order->customer_note,
            // Every step it has passed, when and by whom, as on the order's own page.
            'timeline' => app(StoreOrderTimeline::class)->forPartner($order),
            // Each product as the admin drawer shows it: its picture, its whole name and price.
            'lines' => $order->items->map(function (OrderItem $item) use ($media): array {
                $image = $item->product?->media->first();

                return [
                    'name' => $item->product_name,
                    'variant' => $item->variant_label,
                    'sku' => $item->sku,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price->jsonSerialize(),
                    'total' => $item->line_total->jsonSerialize(),
                    'image_url' => $image === null ? null : $media->url($image->path, $image->disk),
                ];
            })->values()->all(),
            'totals' => [
                ['label' => __('orders.partner_view.subtotal'), 'amount' => $order->subtotal->jsonSerialize(), 'grand' => false],
                ['label' => __('orders.partner_view.discount'), 'amount' => $order->discount->jsonSerialize(), 'grand' => false],
                ['label' => __('orders.partner_view.delivery'), 'amount' => $order->delivery->jsonSerialize(), 'grand' => false],
                ...($platformFee === null ? [] : [
                    ['label' => __('platform_fee.line', ['percent' => $platformFee['percent']]), 'amount' => $platformFee['amount'], 'grand' => false],
                ]),
                ['label' => __('orders.partner_view.total'), 'amount' => $order->total->jsonSerialize(), 'grand' => true],
            ],
            'payment' => $payment === null ? null : [
                'label' => __('orders.unified.payment_states.'.$payment),
                'method' => $order->isCashOnDelivery() ? __('orders.partner_view.cod') : __('orders.partner_view.online'),
            ],
            'href' => $store && $order->website !== null
                ? route('store-orders.show', $order->public_id)
                : route('wholesale.orders.show', $order->public_id),
            'editor' => $editor,
            // "Cancel order", while the business may still cancel it: a storefront
            // order while it is confirmed, never once it is processing; a wholesale order
            // on the same terms as its own page, its money back to the wallet.
            'cancel_url' => $this->cancelUrl($order),
            'cancel_help' => ! $store && $this->cancelUrl($order) !== null
                ? __('orders.wholesale_cancel.help', ['amount' => $order->total->format()])
                : null,
        ];
    }

    /** A stored value, or null when it is blank. */
    protected static function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Where "Cancel order" posts for this order, or null when it may not be
     * cancelled now. The wholesale rule is the wholesale order page's.
     */
    protected function cancelUrl(Order $order): ?string
    {
        if ($order->source === OrderSource::Website) {
            return CancelStoreOrder::mayBeCancelledByPartner($order)
                ? route('store-orders.cancel', $order->public_id)
                : null;
        }

        // An exchange order is the platform's to cancel, not the business's.
        if ($order->source === OrderSource::Exchange) {
            return null;
        }

        $unpaid = $order->status === OrderStatus::PaymentPending
            && $order->payment?->status !== PaymentStatus::Pending
            && ! ($order->payment?->status->isSettled() ?? false);
        $user = auth()->user();

        return ($unpaid || CancelPaidWholesaleOrder::cancellable($order))
            && $user instanceof User
            && $user->can('cancel', $order)
            ? route('wholesale.orders.cancellation.store', $order->public_id)
            : null;
    }

    /**
     * An external store's order: read-only, in the store's own status words.
     *
     * @return array<string, mixed>
     */
    public function external(ExternalOrder $order): array
    {
        $order->loadMissing(['store', 'items']);

        return [
            'id' => $order->public_id,
            'kind' => 'external',
            'kind_label' => __('orders.unified.sources.external'),
            'number' => $order->order_number,
            'secondary_number' => null,
            'store' => $order->store->name,
            'stage' => [
                'label' => (string) ExternalOrderStatusDisplay::label($order->source_status),
                'tone' => ExternalOrderStatusDisplay::tone($order->source_status),
            ],
            'status_detail' => null,
            'placed_at' => $order->placed_at->toIso8601String(),
            'customer' => [
                'name' => $order->customer['name'] ?? null,
                'phone' => $order->customer['phone'] ?? null,
                'email' => $order->customer['email'] ?? null,
            ],
            'address' => self::addressLines($order->shipping_address),
            'note' => $order->note,
            'lines' => $order->items->map(fn (ExternalOrderItem $item) => [
                'name' => $item->name,
                'variant' => $item->variant_label,
                'sku' => $item->sku,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->jsonSerialize(),
                'total' => $item->line_total->jsonSerialize(),
                // An external store's item is not a Banij product: no picture here.
                'image_url' => null,
            ])->values()->all(),
            'totals' => [
                ['label' => __('orders.partner_view.subtotal'), 'amount' => $order->subtotal->jsonSerialize(), 'grand' => false],
                ['label' => __('orders.partner_view.discount'), 'amount' => $order->discount->jsonSerialize(), 'grand' => false],
                ['label' => __('orders.partner_view.delivery'), 'amount' => $order->shipping_total->jsonSerialize(), 'grand' => false],
                ['label' => __('orders.partner_view.total'), 'amount' => $order->total->jsonSerialize(), 'grand' => true],
            ],
            'payment' => $order->payment_status === null ? null : [
                'label' => (string) ExternalOrderStatusDisplay::label($order->payment_status),
                'method' => $order->payment_method,
            ],
            'href' => route('orders.external.show', $order->public_id),
            'editor' => null,
            'cancel_url' => null,
        ];
    }

    /**
     * An address as the lines a person reads, whichever shape it was saved in.
     *
     * @param  array<string, mixed>|null  $address
     * @return list<string>
     */
    public static function addressLines(?array $address): array
    {
        if ($address === null) {
            return [];
        }

        $text = fn (string ...$keys) => collect($keys)
            ->map(fn (string $key) => $address[$key] ?? null)
            ->filter(fn (mixed $value) => is_string($value) && trim($value) !== '')
            ->map(fn (string $value) => trim($value))
            ->unique()
            ->implode(', ');

        return array_values(array_filter([
            $text('line1', 'line_1', 'detailed_address', 'address'),
            $text('line2', 'line_2', 'landmark'),
            $text('area', 'union', 'upazila'),
            $text('city', 'district', 'postcode'),
        ], fn (string $line) => $line !== ''));
    }
}
