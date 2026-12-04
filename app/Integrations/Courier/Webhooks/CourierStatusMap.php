<?php

namespace App\Integrations\Courier\Webhooks;

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Order\Enums\OrderCourierStatus as S;

/**
 * Pathao's, Carrybee's and RedX's status words, and what each means to Banij.
 *
 * Pathao and Carrybee send an event such as `order.delivered`; Pathao may also
 * send `order_status` such as `Delivered` or `In_Transit`. Both are read the
 * same way: lower case, `order.` dropped, `_` and spaces made `-`. RedX sends
 * a status such as `delivery-in-progress`.
 *
 * A word not listed here is unknown: it is kept as it came, nothing moves, and
 * the parcel is flagged for a person. Nothing here records cash collected:
 * "delivered" is not "paid".
 */
final class CourierStatusMap
{
    /** Pathao and Carrybee share one vocabulary. */
    private const PATHAO = [
        'created' => 'note',
        'updated' => 'note',
        'pickup-requested' => S::PickupRequested,
        'assigned-for-pickup' => S::PickupRequested,
        'picked' => S::PickedUp,
        'pickup-failed' => 'review',
        'pickup-cancelled' => S::Cancelled,
        'at-the-sorting-hub' => S::InTransit,
        'in-transit' => S::InTransit,
        'received-at-last-mile-hub' => S::InTransit,
        // With the rider today (D50).
        'assigned-for-delivery' => S::OutForDelivery,
        'delivered' => S::Delivered,
        'partial-delivery' => 'partial',
        'partial-delivered' => 'partial',
        'delivery-failed' => S::FailedDelivery,
        'on-hold' => 'review',
        'returned' => S::ReturnedToOrigin,
        'return' => S::ReturnedToOrigin,
        'returned-to-merchant' => S::ReturnedToOrigin,
        'paid-return' => S::ReturnedToOrigin,
        'return-id-created' => 'note',
        'return-in-transit' => 'note',
        'exchanged' => 'review',
        'exchange' => 'review',
        'paid' => 'note',
        'payment-invoice' => 'note',
    ];

    private const REDX = [
        'pickup-pending' => S::PickupRequested,
        'pickup-in-progress' => S::PickupRequested,
        'picked-up' => S::PickedUp,
        'pickup-completed' => S::PickedUp,
        'ready-for-delivery' => S::InTransit,
        'in-transit' => S::InTransit,
        'delivery-in-progress' => S::OutForDelivery,
        'agent-area-change' => 'note',
        'delivered' => S::Delivered,
        'partial-delivered' => 'partial',
        'agent-hold' => 'review',
        'hold' => 'review',
        'agent-returning' => S::FailedDelivery,
        'returned' => S::ReturnedToOrigin,
        'cancelled' => S::Cancelled,
    ];

    /** The word as it is looked up: `Order.In_Transit` → `in-transit`. */
    public static function normalise(string $raw): string
    {
        $word = strtolower(trim($raw));
        $word = (string) preg_replace('/^order\./', '', $word);

        return (string) preg_replace('/[\s_]+/', '-', $word);
    }

    /** Null for a word Banij does not know. */
    public static function meaning(CourierProviderCode $courier, string $raw): ?CourierStatusMeaning
    {
        $table = match ($courier) {
            CourierProviderCode::Pathao, CourierProviderCode::Carrybee => self::PATHAO,
            CourierProviderCode::Redx => self::REDX,
            default => [],
        };

        $entry = $table[self::normalise($raw)] ?? null;

        return match (true) {
            $entry === null => null,
            $entry === 'note' => CourierStatusMeaning::note(),
            $entry === 'review' => CourierStatusMeaning::review(),
            // Recorded as partly delivered, and still a person's to finish: the rest comes back (D50).
            $entry === 'partial' => CourierStatusMeaning::moveAndReview(S::PartiallyDelivered),
            default => CourierStatusMeaning::move($entry),
        };
    }
}
