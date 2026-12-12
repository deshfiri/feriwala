<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Support\Localization\InternationalMobile;

/**
 * What a business's own "Edit order" starts from: who the order is for, where
 * it goes and the note — never items or money — and whether it may still be
 * changed (only before processing, by someone who runs the store).
 */
class PartnerOrderEditor
{
    public function __construct(
        protected OrderRevisionEligibility $eligibility,
        protected OrderAddressPlace $places,
    ) {}

    /**
     * @return array{url: string, number: int, can_edit: bool, closed_message: string|null, form: array<string, mixed>, places: array<string, mixed>, dialling_codes: array<int, mixed>, lines: array<string, mixed>|null}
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
            // The products, while they may still be changed here (D68).
            'lines' => $open && $managesStore ? $this->lines($order) : null,
        ];
    }

    /**
     * The order's products for the Products tab: only a cash-on-delivery
     * storefront order's — nothing has been paid, so no money moves back.
     *
     * @return array{storefront: string|null, items: list<array<string, mixed>>, urls: array{preview: string, save: string, products: string}}|null
     */
    protected function lines(Order $order): ?array
    {
        if (! in_array($order->source, [OrderSource::Website, OrderSource::Exchange], true) || ! $order->isCashOnDelivery()) {
            return null;
        }

        $order->loadMissing(['items', 'website:id,public_id']);

        return [
            'storefront' => $order->website?->public_id,
            'items' => array_values($order->items->map(fn (OrderItem $item) => [
                'id' => $item->public_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->jsonSerialize(),
                'line_total' => $item->line_total->jsonSerialize(),
            ])->all()),
            'urls' => [
                'preview' => route('store-orders.lines.preview', $order->public_id),
                'save' => route('store-orders.lines', $order->public_id),
                'products' => route('store-orders.products'),
            ],
        ];
    }
}
