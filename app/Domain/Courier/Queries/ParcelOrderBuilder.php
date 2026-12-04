<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AreaAddress;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Models\Order;
use App\Integrations\Courier\Booking\ParcelOrder;

/**
 * An order as a parcel for Pathao, RedX or Carrybee.
 *
 * The same checks as a Steadfast booking (a name, a Bangladeshi mobile, a
 * street), then the place names each courier's own lists are searched with:
 * the delivery area the customer chose at checkout, in Banij's own English
 * names, before what was typed in the address.
 */
class ParcelOrderBuilder
{
    public function __construct(
        protected SteadfastOrderRequestBuilder $steadfast,
        protected DeliveryAreas $areas,
    ) {}

    /**
     * @throws CourierBookingRefused
     */
    public function handle(Order $order): ParcelOrder
    {
        $base = $this->steadfast->handle($order);
        // An order saved before postcodes came with the area gets its area's.
        $address = app(AreaAddress::class)->complete($order->shipping_address ?? []);
        [$area, $district] = $this->chosenPlace($address['area_id'] ?? null);

        $items = $order->items()->get(['product_name', 'variant_label', 'quantity']);
        $names = $items->take(3)->map(fn ($item) => trim($item->product_name.($item->variant_label ? ' ('.$item->variant_label.')' : '')))->all();

        return new ParcelOrder(
            invoice: $base->invoice,
            recipientName: $base->recipientName,
            recipientPhone: $base->recipientPhone,
            recipientAddress: $base->recipientAddress,
            district: $district ?? $this->text($address['district'] ?? null) ?? $this->text($address['city'] ?? null),
            areaNames: array_values(array_unique(array_filter([
                ...$area,
                $this->text($address['city'] ?? null),
                $this->text($address['area'] ?? null),
                $this->text($address['line2'] ?? null),
            ]))),
            postcode: $this->text($address['postcode'] ?? null),
            codAmount: $base->codAmount,
            itemCount: max(1, (int) $items->sum('quantity')),
            weightKg: (float) config('courier.default_weight_kg', 0.5),
            description: $names === [] ? $order->reference : implode(', ', $names),
            note: $this->text($order->customer_note ?? null),
        );
    }

    /**
     * The area chosen at checkout and its other names, and its district.
     *
     * @return array{0: list<string>, 1: string|null}
     */
    protected function chosenPlace(mixed $areaId): array
    {
        $place = is_string($areaId) && $areaId !== '' ? $this->areas->find($areaId) : null;

        if ($place instanceof AddressArea) {
            return [[$place->name_en, ...array_values(array_filter($place->aliases ?? [], 'is_string'))], $place->district->name_en ?? null];
        }

        if ($place instanceof BdLocation) {
            $names = [$place->name_en];
            $district = null;

            for ($node = $place; $node !== null; $node = $node->parentLocation) {
                if ($node->type->value === 'district') {
                    $district = $node->name_en;
                    break;
                }
            }

            return [$names, $district];
        }

        return [[], null];
    }

    protected function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
