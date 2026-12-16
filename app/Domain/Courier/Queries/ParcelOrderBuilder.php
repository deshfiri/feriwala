<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AreaAddress;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Integrations\Courier\Booking\ParcelOrder;
use Illuminate\Support\Collection;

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
        protected DeliveryWeightSettings $weights,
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

        $items = $order->items()->with(['product', 'variant'])->get();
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
                $this->text($address['line2'] ?? null) ?? $this->text($address['line_2'] ?? null),
            ]))),
            postcode: $this->text($address['postcode'] ?? null),
            codAmount: $base->codAmount,
            itemCount: max(1, (int) $items->sum('quantity')),
            weightKg: $this->weight($order, $items),
            description: $names === [] ? $order->reference : implode(', ', $names),
            note: $this->text($order->customer_note ?? null),
        );
    }

    /**
     * What the parcel weighs, in kilograms, for the courier's own charge.
     *
     * A wholesale parcel is many units of a product, so it is weighed: each
     * unit's own weight, or the default piece's, and never under the usual small
     * parcel. A storefront order keeps the usual weight it has always been
     * booked at.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    protected function weight(Order $order, Collection $items): float
    {
        $usual = (float) config('courier.default_weight_kg', 0.5);

        if ($order->source !== OrderSource::ErpWholesale) {
            return $usual;
        }

        $grams = $items->sum(fn (OrderItem $item): int => $item->quantity
            * max(0, ($item->variant ?? $item->product)?->logistics()->unitWeightGrams() ?? $this->weights->defaultItemGrams()));

        return max($usual, $grams / 1000);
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
