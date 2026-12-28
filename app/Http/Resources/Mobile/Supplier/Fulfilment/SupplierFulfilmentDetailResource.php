<?php

namespace App\Http\Resources\Mobile\Supplier\Fulfilment;

use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Resources\Mobile\MoneyResource;
use App\Http\Resources\Mobile\Supplier\Payables\SupplierPlatformFeeResource;
use Illuminate\Http\Request;

/**
 * A fulfilment commitment in full: the summary and its status history.
 *
 * @mixin SupplierFulfilmentCommitment
 */
class SupplierFulfilmentDetailResource extends SupplierFulfilmentResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payable = $this->findPayable();
        $breakdown = $payable === null ? null : app(SupplierPayableBreakdowns::class)->of($payable);

        return [
            ...parent::toArray($request),
            /** Added 2026-12-29: true when the supplier itself declined it, false when Banij cancelled it. */
            'was_declined' => $this->wasDeclined(),
            /** Added in D140: the Platform fee on what the supplier is paid for this order; null when there is none. */
            'platform_fee' => SupplierPlatformFeeResource::nullable($breakdown),
            /** Added in D140: what the supplier gets for this order, after units taken off and the Platform fee; null while nothing pays for it. */
            'net_amount' => MoneyResource::nullable($breakdown?->net),
            'history' => $this->statusHistory->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                'changed_by' => $change->source->label(),
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => WithdrawSupplierCommitment::inWords($change->reason),
            ])->values()->all(),
        ];
    }
}
