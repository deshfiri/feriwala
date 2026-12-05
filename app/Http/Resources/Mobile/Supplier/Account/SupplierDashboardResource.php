<?php

namespace App\Http\Resources\Mobile\Supplier\Account;

use App\Domain\Supplier\Models\Supplier;
use App\Http\Resources\Mobile\MoneyResource;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Supplier landing screen: where the application stands and, once approved,
 * the headline figures.
 *
 * The `@var` on each figure is what the published API document reads: without
 * it the generator cannot see through the snapshot array and calls every count
 * a string.
 *
 * @property array{
 *     supplier: Supplier,
 *     snapshot: array{
 *         active_listings: int,
 *         pending_listings: int,
 *         active_offers: int,
 *         stock_available: int,
 *         withdrawals_pending: int,
 *         payables: array{pending: Money, eligible: Money, settled: Money},
 *         wallet: array{total: Money, available: Money, available_for_withdrawal: Money, reserved: Money}|null,
 *     }|null,
 * } $resource
 */
class SupplierDashboardResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Supplier $supplier */
        $supplier = $this->resource['supplier'];
        $snapshot = $this->resource['snapshot'];

        return [
            /**
             * Where the supplier is in the approval funnel.
             *
             * @var 'draft'|'verification_pending'|'kyc_pending'|'under_review'|'correction_required'|'approved'|'rejected'|'suspended'|'closed'
             */
            'status' => $supplier->status->value,
            /**
             * The status in the supplier's language, ready to show.
             *
             * @var string
             */
            'status_label' => $supplier->status->label(),
            /**
             * Only an approved, un-suspended supplier has a snapshot.
             *
             * @var bool
             */
            'is_operational' => $supplier->isOperational(),
            /** `null` until the supplier is operational. */
            'snapshot' => $snapshot === null ? null : [
                /**
                 * Listings approved in full or in part.
                 *
                 * @var int
                 */
                'active_listings' => $snapshot['active_listings'],
                /**
                 * Listings submitted, under review or sent back for correction.
                 *
                 * @var int
                 */
                'pending_listings' => $snapshot['pending_listings'],
                /**
                 * Offers that are active.
                 *
                 * @var int
                 */
                'active_offers' => $snapshot['active_offers'],
                /**
                 * Units of stock held on the supplier's offers, in total.
                 *
                 * @var int
                 */
                'stock_available' => $snapshot['stock_available'],
                /**
                 * Withdrawal requests that are requested or under review.
                 *
                 * @var int
                 */
                'withdrawals_pending' => $snapshot['withdrawals_pending'],
                /** Payable totals by state. */
                'payables' => [
                    'pending' => new MoneyResource($snapshot['payables']['pending']),
                    'eligible' => new MoneyResource($snapshot['payables']['eligible']),
                    'settled' => new MoneyResource($snapshot['payables']['settled']),
                ],
                /** `null` when the supplier has no wallet yet. */
                'wallet' => $snapshot['wallet'] === null ? null : [
                    'total' => new MoneyResource($snapshot['wallet']['total']),
                    'available' => new MoneyResource($snapshot['wallet']['available']),
                    'available_for_withdrawal' => new MoneyResource($snapshot['wallet']['available_for_withdrawal']),
                    'reserved' => new MoneyResource($snapshot['wallet']['reserved']),
                ],
            ],
        ];
    }
}
