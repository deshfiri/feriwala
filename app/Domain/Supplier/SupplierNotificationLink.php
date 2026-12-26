<?php

namespace App\Domain\Supplier;

/**
 * Where a vendor acts on one of its notifications (D131): the listing,
 * product, order, payable or withdrawal it is about, read from the ids the
 * notification stored. The bell page, the email's button and the mobile app
 * all take it from here, so every notification opens the same page.
 */
final class SupplierNotificationLink
{
    /**
     * @param  array<string, mixed>  $data  a stored notification's data: its event and ids
     */
    public static function for(array $data): ?string
    {
        $event = (string) ($data['event'] ?? '');
        $id = fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return match (true) {
            $id('item_id') !== null => route('supplier.allocations.show', $id('item_id')),
            $id('commitment_id') !== null => route('supplier.fulfilment.show', $id('commitment_id')),
            $id('listing_id') !== null => route('supplier.listings.show', $id('listing_id')),
            $id('lot_id') !== null => route('supplier.listing-lots.show', $id('lot_id')),
            $id('offer_id') !== null => route('supplier.offers.show', $id('offer_id')),
            $id('payable_id') !== null => route('supplier.payables.show', $id('payable_id')),
            $id('withdrawal_id') !== null => route('supplier.withdrawals.show', $id('withdrawal_id')),
            $event === 'supplier.payable_reversal_settled' => route('supplier.payables.index'),
            str_starts_with($event, 'decision.stock_update.') => route('supplier.stock.index'),
            $event === 'learning.video_published' => $id('video') !== null
                ? route('supplier.learning.show', $id('video'))
                : route('supplier.learning.index'),
            str_starts_with($event, 'restriction.') => route('supplier.dashboard'),
            // A support ticket's own page (D137).
            str_starts_with($event, 'support.ticket.') && $id('ticket') !== null => route('supplier.support.show', $id('ticket')),
            str_starts_with($event, 'supplier.kyc_') || str_starts_with($event, 'supplier.reverif') => route('supplier.kyc.create'),
            default => null,
        };
    }
}
