<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Support\Localization\InternationalMobile;

/**
 * What a business's own "Edit order" starts from (D68, amended 2026-12-13):
 * who the order is for, where it goes and the note; on a cash-on-delivery
 * storefront order also its products, their prices and the discount — the
 * same editor Banij staff use, holding only what the business may change. It
 * may be changed only before processing, by someone who runs the store.
 */
class PartnerOrderEditor
{
    public function __construct(
        protected OrderRevisionEligibility $eligibility,
        protected OrderAddressPlace $places,
        protected StorefrontProductOptions $options,
        protected AmendWholesaleOrder $wholesale,
    ) {}

    /**
     * @return array{url: string, preview_url: string|null, number: int, can_edit: bool, closed_message: string|null, form: array<string, mixed>, places: array<string, mixed>, dialling_codes: array<int, mixed>, amend: array<string, mixed>|null}
     */
    public function for(Order $order, bool $managesStore, ?string $url = null): array
    {
        $editable = fn (?array $values, array $fields) => $values === null ? null : array_intersect_key(
            $values,
            array_flip(array_values(array_intersect($fields, array_keys($values)))),
        );

        $blocker = $this->eligibility->blocker($order);
        $open = $blocker === null && ReviseOrderDetails::accountMayRevise($order);
        $closed = __('orders.revision.refused.account_window_closed');

        return [
            'url' => $url ?? route('store-orders.details', $order->public_id),
            // What saving would do, where an address in another zone may change the total (D161).
            'preview_url' => $order->source === OrderSource::Website ? route('store-orders.lines.preview', $order->public_id) : null,
            'number' => $order->revision_number,
            'can_edit' => $open && $managesStore,
            // Why there is no Edit button, when the order has moved on.
            'closed_message' => $open || ! is_string($closed) ? null : $closed,
            'form' => [
                'customer' => $editable($order->customer, ReviseOrderDetails::CUSTOMER_FIELDS),
                'shipping_address' => $editable($order->shipping_address, ReviseOrderDetails::ADDRESS_FIELDS),
                'billing_address' => $editable($order->billing_address, ReviseOrderDetails::ADDRESS_FIELDS),
                'customer_note' => $order->customer_note,
            ],
            'places' => [
                'shipping_address' => $this->places->of($order->shipping_address),
                'billing_address' => $this->places->of($order->billing_address),
            ],
            'dialling_codes' => app(InternationalMobile::class)->options(),
            // The products, prices and discount, while they may still be changed here (D68).
            'amend' => $open && $managesStore ? $this->amend($order) : null,
        ];
    }

    /**
     * The Products and Pricing tabs: only a cash-on-delivery storefront
     * order's — nothing has been paid, so no money moves back. Every figure is
     * the server's own; the editor never works out a total.
     *
     * @return array<string, mixed>|null
     */
    protected function amend(Order $order): ?array
    {
        if ($order->source === OrderSource::ErpWholesale) {
            return $this->wholesale($order);
        }

        if (! in_array($order->source, [OrderSource::Website, OrderSource::Exchange], true) || ! $order->isCashOnDelivery() || $order->website_id === null) {
            return null;
        }

        $order->loadMissing('items');
        $images = $this->options->lineImages($order->items);

        return [
            'reference' => $order->reference,
            'lines_editable' => true,
            'lines' => array_values($order->items->map(fn (OrderItem $item) => [
                'id' => $item->public_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->toDecimal(),
                'price' => $item->unit_price->jsonSerialize(),
                'line_total' => $item->line_total->jsonSerialize(),
                'image' => $images[(string) $item->public_id] ?? null,
            ])->all()),
            'discount' => $order->discount->toDecimal(),
            'delivery' => $order->delivery->toDecimal(),
            'totals' => [
                'subtotal' => $order->subtotal->jsonSerialize(),
                'discount' => $order->discount->jsonSerialize(),
                'delivery' => $order->delivery->jsonSerialize(),
                'tax' => $order->tax->jsonSerialize(),
                'total' => $order->total->jsonSerialize(),
            ],
            // Prices and the discount within Banij's pricing rules; the delivery
            // charge follows Banij's delivery rates and stays staff's.
            'can' => ['revise_items' => true, 'revise_prices' => true, 'edit_delivery' => false],
            'urls' => [
                'preview' => route('store-orders.lines.preview', $order->public_id),
                'save' => route('store-orders.lines', $order->public_id),
                'products' => route('store-orders.products', ['order' => $order->public_id]),
            ],
        ];
    }

    /**
     * A paid wholesale order's products and quantities, until Banij starts on it
     * (D71). Its prices and charges are Banij's: shown, never edited here.
     *
     * @return array<string, mixed>|null
     */
    protected function wholesale(Order $order): ?array
    {
        if (! AmendWholesaleOrder::accountMayChange($order) || $this->wholesale->moneyBlocker($order) !== null) {
            return null;
        }

        $order->loadMissing('items');
        $images = $this->options->lineImages($order->items);

        return [
            'reference' => $order->reference,
            'lines_editable' => true,
            'lines' => array_values($order->items->map(fn (OrderItem $item) => [
                'id' => $item->public_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->toDecimal(),
                'price' => $item->unit_price->jsonSerialize(),
                'line_total' => $item->line_total->jsonSerialize(),
                'image' => $images[(string) $item->public_id] ?? null,
            ])->all()),
            'discount' => $order->discount->toDecimal(),
            'delivery' => $order->delivery->toDecimal(),
            'extra_charge' => null,
            // Paid already: what a save adds or takes off moves the moment it is made.
            'settles_at_once' => true,
            'totals' => [
                'subtotal' => $order->subtotal->jsonSerialize(),
                'discount' => $order->discount->jsonSerialize(),
                'delivery' => $order->delivery->jsonSerialize(),
                'tax' => $order->tax->jsonSerialize(),
                'platform_fee' => $order->platformFeeLine(),
                'total' => $order->total->jsonSerialize(),
            ],
            'can' => ['revise_items' => true, 'revise_prices' => false, 'edit_delivery' => false],
            'urls' => [
                'preview' => route('wholesale.orders.lines.preview', $order->public_id),
                'save' => route('wholesale.orders.lines', $order->public_id),
                'products' => route('wholesale.orders.products', $order->public_id),
            ],
            // How to pay for a change the wallet cannot cover (D71).
            'payment_options' => app(WholesaleChangePanel::class)->options($order),
        ];
    }
}
