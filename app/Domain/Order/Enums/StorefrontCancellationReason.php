<?php

namespace App\Domain\Order\Enums;

/**
 * Why a storefront's customer cancelled their order, as the shop's checkout
 * offers it (contract §6.1.2, additive). A fixed list, so what the customer
 * chose reads the same in every report; written into the order's
 * cancellation record for staff. Optional: an older storefront sends none.
 */
enum StorefrontCancellationReason: string
{
    case ChangedMind = 'changed_mind';
    case OrderedByMistake = 'ordered_by_mistake';
    case FoundBetterPrice = 'found_better_price';
    case DeliveryTooSlow = 'delivery_too_slow';
    case WrongItemOrSize = 'wrong_item_or_size';
    case PaymentProblem = 'payment_problem';
    case Other = 'other';

    /** The record's wording (staff read it; English, like every status reason). */
    public function sentence(): string
    {
        return match ($this) {
            self::ChangedMind => 'The customer changed their mind.',
            self::OrderedByMistake => 'The customer ordered by mistake.',
            self::FoundBetterPrice => 'The customer found a better price elsewhere.',
            self::DeliveryTooSlow => 'The delivery would take too long for the customer.',
            self::WrongItemOrSize => 'The customer chose the wrong item, size or colour.',
            self::PaymentProblem => 'The customer had a problem paying.',
            self::Other => 'The customer gave another reason.',
        };
    }
}
