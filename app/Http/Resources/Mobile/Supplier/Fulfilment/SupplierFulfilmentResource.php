<?php

namespace App\Http\Resources\Mobile\Supplier\Fulfilment;

use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Http\Resources\Mobile\MoneyResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the Supplier's fulfilment commitments.
 *
 * Deliberately narrow: product, SKU, quantity, dates and status. Never the
 * buyer's identity or address.
 *
 * @mixin SupplierFulfilmentCommitment
 */
class SupplierFulfilmentResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $offer = $this->offer;
        $supplied = $this->suppliedItem();
        $rate = $supplied['rate'];

        // The verbs a Supplier sees for themselves ("decline", never "cancel"),
        // derived from the same transitionsTo() the web reads. `fail` is never
        // offered: a Supplier does not mark their own commitment Failed.
        $actionsByTransition = [
            FulfilmentCommitmentStatus::Confirmed->value => 'confirm',
            FulfilmentCommitmentStatus::Preparing->value => 'start_preparing',
            FulfilmentCommitmentStatus::Ready->value => 'mark_ready',
            FulfilmentCommitmentStatus::HandedOver->value => 'confirm_handover',
            FulfilmentCommitmentStatus::Cancelled->value => 'decline',
        ];

        return [
            /** Public identifier (ULID). */
            'id' => $this->public_id,
            'reference' => $this->reference,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'status_tone' => $this->status->tone(),
            'is_terminal' => $this->status->isTerminal(),
            'product_name' => $supplied['product_name'],
            'sku' => $supplied['sku'],
            'quantity' => $this->quantity,
            // Added in D131: the purchase request from Banij as the vendor sees it.
            'variant' => $supplied['variant'],
            /** Null for a stock order Banij placed for its own warehouse. */
            'order_reference' => $supplied['order_reference'],
            /** Added in D131 release 3: Banij ordering stock, with no customer order. */
            'is_stock_order' => $this->isStockOrder(),
            'rate' => $rate === null ? null : new MoneyResource($rate),
            'total' => $rate === null ? null : new MoneyResource($rate->multipliedBy($this->quantity)),
            'allocated_at' => $this->created_at?->toIso8601String(),
            'pickup_instructions' => $this->pickup_instructions,
            'handed_over_at' => $this->handed_over_at?->toIso8601String(),
            'receipt' => $this->receipt === null ? null : [
                'received' => $this->receipt->received_quantity,
                'approved' => $this->receipt->approved_quantity,
                'rejected' => $this->receipt->rejected_quantity,
                'condition' => $this->receipt->condition,
                'note' => $this->receipt->note,
            ],
            'supply_mode' => $offer->supply_mode->value,
            'supply_mode_label' => $offer->supply_mode->label(),
            'lead_time_days' => $offer->lead_time_days,
            'due_at' => $this->due_at?->toIso8601String(),
            'confirmation_due_at' => $this->confirmation_due_at?->toIso8601String(),
            /** When true, `confirm` needs `expected_ready_at`: nothing else fixes a date. */
            'needs_expected_ready_at' => $offer->supply_mode !== SupplyMode::ReadyStock
                && $offer->expected_availability_at === null
                && $offer->lead_time_days === null,
            'expected_ready_at' => $this->expected_ready_at?->toIso8601String(),
            'failed_reason' => $this->failed_reason,
            'cancelled_reason' => WithdrawSupplierCommitment::inWords($this->cancelled_reason),
            /** The `action` values `advance` accepts right now. */
            'available_actions' => array_values(array_filter(array_map(
                fn (FulfilmentCommitmentStatus $to) => $actionsByTransition[$to->value] ?? null,
                $this->status->transitionsTo(),
            ))),
        ];
    }
}
