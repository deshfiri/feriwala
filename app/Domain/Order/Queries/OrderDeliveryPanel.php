<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\ReturnChargeRate;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What the order page shows about delivery outcomes and their charges (D55),
 * and what the "Update delivery status" modal needs to open. Every figure
 * comes from the server; the page only shows it.
 */
class OrderDeliveryPanel
{
    public function __construct(protected ReturnChargeRate $rate) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Order $order, ?User $actor = null, bool $withControls = true): array
    {
        $online = $order->payment?->gateway !== null;
        $outcomes = OrderDeliveryOutcome::query()->where('order_id', $order->id)->with('actor:id,name')->orderByDesc('revision')->get();
        $charges = OrderDeliveryCharge::query()->where('order_id', $order->id)->orderBy('id')->get();

        return [
            'can_record' => $withControls
                && $actor !== null
                && $order->delivery_status !== OrderDeliveryStatus::NotShipped
                && Gate::forUser($actor)->allows('transition', $order),
            'delivery_status' => ['value' => $order->delivery_status->value, 'label' => $order->delivery_status->label()],
            'payment_method' => $online ? 'online' : 'cod',
            'original_cod' => ($online ? $order->total->minus($order->total) : $order->total)->jsonSerialize(),
            'original_delivery' => $order->delivery->jsonSerialize(),
            'return_percent' => $this->rate->percent(),
            'outcomes' => array_map(fn (DeliveryOutcome $outcome) => ['value' => $outcome->value, 'label' => $outcome->label()], DeliveryOutcome::cases()),
            'responsibilities' => array_map(fn (ChargeResponsibility $party) => ['value' => $party->value, 'label' => $party->label()], ChargeResponsibility::cases()),
            'history' => $outcomes->map(fn (OrderDeliveryOutcome $outcome) => [
                'id' => $outcome->public_id,
                'revision' => $outcome->revision,
                'outcome' => $outcome->outcome->value,
                'outcome_label' => $outcome->outcome->label(),
                'source' => $outcome->source,
                'original_cod' => $outcome->original_cod_amount->jsonSerialize(),
                'collected_cod' => $outcome->collected_cod_amount?->jsonSerialize(),
                'cod_adjustment' => $outcome->cod_adjustment_amount->jsonSerialize(),
                'adjustment_reason' => $outcome->adjustment_reason,
                'delivery_charge_collected' => $outcome->delivery_charge_collected?->jsonSerialize(),
                'return_status' => $outcome->return_status->value,
                'return_status_label' => $outcome->return_status->label(),
                'return_charge' => $outcome->return_charge_amount->jsonSerialize(),
                'return_charge_percent' => $outcome->return_charge_percent,
                'responsibility' => $outcome->responsibility?->value,
                'responsibility_label' => $outcome->responsibility?->label(),
                'courier_reference' => $outcome->courier_reference,
                'remarks' => $outcome->remarks,
                'has_evidence' => $outcome->evidence_path !== null,
                'recorded_by' => $outcome->actor?->name,
                'recorded_at' => $outcome->created_at->toIso8601String(),
            ])->values()->all(),
            'charges' => $charges->map(fn (OrderDeliveryCharge $charge) => [
                'id' => $charge->public_id,
                'kind' => $charge->kind->value,
                'kind_label' => $charge->kind->label(),
                'party' => $charge->party->value,
                'party_label' => $charge->party->label(),
                'amount' => $charge->amount->jsonSerialize(),
                'status' => $charge->status->value,
                'status_label' => $charge->status->label(),
                'tone' => $charge->status->tone(),
                'is_reversal' => $charge->isReversal(),
                'posted_at' => $charge->posted_at->toIso8601String(),
                'settled_at' => $charge->settled_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
