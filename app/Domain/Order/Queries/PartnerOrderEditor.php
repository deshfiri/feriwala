<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Models\Order;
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
     * @return array{url: string, number: int, can_edit: bool, closed_message: string|null, form: array<string, mixed>, places: array<string, mixed>, dialling_codes: array<int, mixed>}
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
        ];
    }
}
