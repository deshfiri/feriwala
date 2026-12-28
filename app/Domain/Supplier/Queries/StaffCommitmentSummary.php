<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Models\User;

/**
 * A vendor order as staff see it on the order page and on a stock order's
 * page (D131): its state, the steps staff may take, the pickup instructions,
 * Banij's check and the history. One shape, so the panel reads it the same
 * wherever it is drawn.
 */
final class StaffCommitmentSummary
{
    /**
     * @return array<string, mixed>
     */
    public static function for(SupplierFulfilmentCommitment $commitment, SupplierOffer $offer, bool $canManage): array
    {
        // Every transition this batch ships is staff-initiated -- see
        // AdvanceSupplierFulfilmentCommitment. A Supplier confirming their
        // own commitment is Advanced Order Management's own dependency, not
        // built here; the UI must say so rather than imply self-service
        // exists.
        $actionsByTransition = [
            FulfilmentCommitmentStatus::Confirmed->value => 'confirm',
            FulfilmentCommitmentStatus::Preparing->value => 'start_preparing',
            FulfilmentCommitmentStatus::Ready->value => 'mark_ready',
            // Banij's collection team has the goods; checking them is its own form (D131).
            FulfilmentCommitmentStatus::UnderVerification->value => 'collect',
            FulfilmentCommitmentStatus::Failed->value => 'fail',
            FulfilmentCommitmentStatus::Cancelled->value => 'cancel',
        ];

        return [
            'id' => $commitment->public_id,
            'status' => $commitment->status->value,
            'status_label' => $commitment->status->label(),
            'status_tone' => $commitment->status->tone(),
            'is_terminal' => $commitment->status->isTerminal(),
            'is_staff_managed' => true,
            'supply_mode' => $offer->supply_mode->value,
            'supply_mode_label' => $offer->supply_mode->label(),
            'lead_time_days' => $offer->lead_time_days,
            'fulfilment_capacity' => $offer->fulfilment_capacity,
            'quantity' => $commitment->quantity,
            'due_at' => $commitment->due_at?->toIso8601String(),
            'confirmed_at' => $commitment->confirmed_at?->toIso8601String(),
            'failed_reason' => $commitment->failed_reason,
            'failed_at' => $commitment->failed_at?->toIso8601String(),
            'cancelled_reason' => WithdrawSupplierCommitment::inWords($commitment->cancelled_reason),
            'cancelled_at' => $commitment->cancelled_at?->toIso8601String(),
            'reference' => $commitment->reference,
            'pickup_instructions' => $commitment->pickup_instructions,
            'handed_over_at' => $commitment->handed_over_at?->toIso8601String(),
            'collected_at' => $commitment->collected_at?->toIso8601String(),
            'can_check' => $canManage && $commitment->status === FulfilmentCommitmentStatus::UnderVerification,
            'can_set_pickup' => $canManage && ! $commitment->status->isHandedOver() && ! $commitment->status->isTerminal(),
            'receipt' => $commitment->receipt === null ? null : [
                'received' => $commitment->receipt->received_quantity,
                'approved' => $commitment->receipt->approved_quantity,
                'rejected' => $commitment->receipt->rejected_quantity,
                'condition' => $commitment->receipt->condition,
                'note' => $commitment->receipt->note,
            ],
            'can_manage' => $canManage,
            'available_actions' => $canManage
                ? array_values(array_filter(
                    array_map(
                        fn (FulfilmentCommitmentStatus $to) => $actionsByTransition[$to->value] ?? null,
                        $commitment->status->transitionsTo(),
                    ),
                ))
                : [],
            'history' => $commitment->statusHistory->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                // Null for a Supplier's own action -- there is no `users`
                // row to name (D25) -- so the source stands in: "Supplier"
                // reads better than a blank attribution.
                'changed_by' => self::historyActorLabel($change->changedBy, $change->source),
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => WithdrawSupplierCommitment::inWords($change->reason),
            ])->all(),
        ];
    }

    protected static function historyActorLabel(?User $changedBy, SupplierStatusChangeSource $source): string
    {
        if ($changedBy === null) {
            return $source->label();
        }

        return $changedBy->name;
    }
}
