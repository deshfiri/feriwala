<?php

use App\Support\Feedback\BulkActionToast;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The one notification a bulk action ends with (2026-12-16): what was done,
 * what was not and why, and never a count of nothing.
 */

/** @return array{name: string|null, reason: string} */
function bulkToastRefusal(?string $name, string $reason = 'No parcel booked.'): array
{
    return ['name' => $name, 'reason' => $reason];
}

it('says only what happened', function (int $changed, int $unchanged, array $refused, string $type, string $message, array $details) {
    expect(BulkActionToast::make('orders.admin.bulk.moved', $changed, $unchanged, $refused, ['step' => 'Packed']))->toBe([
        'type' => $type,
        'message' => $message,
        'details' => $details,
    ]);
})->with([
    'all moved' => [11, 0, [], 'success', '11 orders moved to Packed', []],
    'one moved' => [1, 0, [], 'success', '1 order moved to Packed', []],
    'some were there already' => [9, 2, [], 'success', '9 orders moved to Packed, 2 already there', []],
    'all there already' => [0, 3, [], 'info', 'No orders moved, 3 already there', []],
    'some refused' => [9, 0, [bulkToastRefusal('ORD-1')], 'warning', '9 orders moved to Packed, 1 not moved', ['ORD-1 — No parcel booked.']],
    'all refused' => [0, 0, [bulkToastRefusal('ORD-1'), bulkToastRefusal('ORD-2')], 'error', '2 orders not moved', ['ORD-1, ORD-2 — No parcel booked.']],
    'a bit of each' => [1, 1, [bulkToastRefusal('ORD-1')], 'warning', '1 order moved to Packed, 1 already there, 1 not moved', ['ORD-1 — No parcel booked.']],
]);

it('gives each reason one line, naming the first three it stopped', function () {
    $refused = [
        ...array_map(fn (int $number) => bulkToastRefusal("ORD-{$number}", 'The courier could not be reached.'), range(1, 8)),
        bulkToastRefusal('ORD-9', 'You may not change this order.'),
        // Gone since: there is no name to give, only the reason.
        bulkToastRefusal(null, 'Order not found.'),
    ];

    expect(BulkActionToast::make('orders.admin.bulk.moved', 0, 0, $refused)['details'])->toBe([
        'ORD-1, ORD-2, ORD-3 +5 — The courier could not be reached.',
        'ORD-9 — You may not change this order.',
        'Order not found.',
    ]);
});

it('has its words for every bulk action, in both languages', function (string $words, string $locale) {
    app()->setLocale($locale);

    // What each could end with: nothing done, one, several, and all refused.
    foreach ([[0, 2, 0], [1, 2, 1], [5, 2, 2], [0, 0, 1], [0, 0, 4]] as [$changed, $unchanged, $refused]) {
        $toast = BulkActionToast::make(
            $words,
            $changed,
            // A batch waits for a decision or it is closed: no entry is "already" decided.
            str_ends_with($words, 'listing_lots.decided') ? 0 : $unchanged,
            array_fill(0, $refused, bulkToastRefusal('ORD-1')),
            ['step' => 'Packed', 'outcome' => 'Delivered'],
        );

        // A missing line would come back as its own key.
        expect($toast['message'])->not->toContain($words)->not->toContain('|')->not->toContain(':')
            // One kind of digit in a sentence: the count's own, never typed into the words.
            ->and(preg_match('/[০-৯]/u', $toast['message']))->toBe(0);
    }
})->with([
    'orders.admin.bulk.moved',
    'orders.admin.bulk.moved_on',
    'orders.admin.bulk.booked',
    'delivery_outcome.bulk.recorded',
    'catalog.products.bulk.changed',
    'supplier.admin.payables.bulk_settled',
    'supplier.admin.listing_lots.decided',
])->with(['en', 'bn']);
