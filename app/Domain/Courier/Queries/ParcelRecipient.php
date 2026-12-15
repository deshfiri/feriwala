<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;

/**
 * Who a parcel is handed to: the name and number a courier is given and the
 * label prints, read only from what the order froze at placement.
 *
 * A storefront order goes to its customer. A wholesale order goes to the
 * contact of the address it is delivered to, who is often not the person who
 * placed it; that person stands in where the address names nobody.
 */
final class ParcelRecipient
{
    public static function name(Order $order): ?string
    {
        $customer = $order->customer;
        $address = $order->shipping_address ?? [];
        $person = [$customer['name'] ?? null, $customer['contact_name'] ?? null];
        $contact = [$address['contact_name'] ?? null];

        return self::first(self::addressFirst($order) ? [...$contact, ...$person] : [...$person, ...$contact]);
    }

    public static function mobile(Order $order): ?string
    {
        $customer = $order->customer;
        $address = $order->shipping_address ?? [];
        $person = [$customer['mobile'] ?? null];
        $contact = [$address['contact_mobile'] ?? null];

        return self::first([
            ...(self::addressFirst($order) ? [...$contact, ...$person] : [...$person, ...$contact]),
            $customer['phone'] ?? null,
        ]);
    }

    private static function addressFirst(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale;
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private static function first(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
