<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\DeliveryAttemptLimit;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Models\PartnerStorefrontProfit;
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
    public function __construct(
        protected ReturnChargeRate $rate,
        protected DeliveryAttemptLimit $limit,
        protected ResendUndeliveredOrder $resend,
        protected RequestUndeliveredRefund $refund,
        protected DeliveryOutcomeSettlement $settlement,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Order $order, ?User $actor = null, bool $withControls = true): array
    {
        $online = $order->payment?->gateway !== null;
        $outcomes = OrderDeliveryOutcome::query()->where('order_id', $order->id)->with('actor:id,name')->orderByDesc('revision')->get();
        $charges = OrderDeliveryCharge::query()->where('order_id', $order->id)->orderBy('id')->get();
        $uncounted = OrderDeliveryOutcome::awaitsCount($order);

        return [
            'can_record' => $withControls
                && $actor !== null
                && ($uncounted || DeliveryOutcomeSettlement::isOpen($order))
                && Gate::forUser($actor)->allows('transition', $order),
            // Partly delivered, and nobody has recorded what the customer kept (D74):
            // that is all the dialog asks then.
            'awaits_count' => $uncounted,
            'earns_profit' => $order->source === OrderSource::Website,
            'paid_profit' => $withControls && $uncounted ? $this->paidProfit($order) : null,
            'delivery_status' => ['value' => $order->delivery_status->value, 'label' => $order->delivery_status->label()],
            'payment_method' => $online ? 'online' : 'cod',
            'original_cod' => ($online ? $order->total->minus($order->total) : $order->total)->jsonSerialize(),
            'original_delivery' => $order->delivery->jsonSerialize(),
            'return_percent' => $this->rate->percent(),
            // What the parcel coming back will cost, by today's setting (D55).
            'return_charge' => $this->rate->chargeFor($order->delivery)->jsonSerialize(),
            // A partial delivery asks how many of each line the customer kept (D65).
            'lines' => $order->items()->get()->map(fn (OrderItem $item) => [
                'id' => $item->public_id,
                'product' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
            ])->values()->all(),
            'outcomes' => array_map(fn (DeliveryOutcome $outcome) => ['value' => $outcome->value, 'label' => $outcome->label()], DeliveryOutcome::OFFERED),
            'responsibilities' => array_map(fn (ChargeResponsibility $party) => ['value' => $party->value, 'label' => $party->label()], ChargeResponsibility::CHOSEN),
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
            'undelivered' => $this->undelivered($order, $actor, $withControls, $online),
        ];
    }

    /**
     * What the Partner was credited for the order before anybody counted what its
     * customer kept (D74); null when nothing was.
     *
     * @return array<string, mixed>|null
     */
    protected function paidProfit(Order $order): ?array
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first();

        return $profit?->status === StorefrontProfitStatus::Released ? $profit->netCredited()->jsonSerialize() : null;
    }

    /**
     * An order that did not reach its customer (D56): which attempt it is on,
     * whether it can be sent again or refunded, and what happened so far. Null
     * for an order with nothing undelivered about it.
     *
     * @return array<string, mixed>|null
     */
    protected function undelivered(Order $order, ?User $actor, bool $withControls, bool $online): ?array
    {
        $resends = OrderRedelivery::query()->where('order_id', $order->id)->with('actor:id,name')->orderBy('attempt')->get();
        $refund = OrderUndeliveredRefund::query()->where('order_id', $order->id)->latest('id')->first();
        $stuck = in_array($order->delivery_status, [...RequestUndeliveredRefund::UNDELIVERED, OrderDeliveryStatus::Refunded], true)
            && ! $this->settlement->wasDelivered($order);

        if (! $stuck && $resends->isEmpty() && $refund === null) {
            return null;
        }

        $allowed = $withControls && $actor !== null && Gate::forUser($actor)->allows('transition', $order);
        $resendRefusal = $this->resend->refusal($order);
        $refundRefusal = $online ? $this->refund->refusal($order) : null;
        $refundAmount = $online && $refundRefusal === null && $order->payment !== null
            ? $this->refund->amount($order)
            : null;

        return [
            'attempt' => OrderRedelivery::currentAttempt($order),
            'limit' => $this->limit->attempts(),
            'can_resend' => $allowed && $resendRefusal === null,
            'resend_refusal' => $stuck ? $resendRefusal : null,
            'suggested_charge' => ($online ? $order->delivery : $order->delivery->minus($order->delivery))->toDecimal(),
            'can_refund' => $allowed && $online && $refundRefusal === null && $refundAmount?->isPositive() === true,
            'refund_amount' => $refundAmount?->jsonSerialize(),
            'refund' => $refund === null ? null : [
                'status' => $refund->status->value,
                'status_label' => $refund->status->label(),
                'tone' => $refund->status->tone(),
                'amount' => $refund->amount->jsonSerialize(),
                'reason' => $refund->reason,
                'requested_at' => $refund->created_at->toIso8601String(),
            ],
            'resends' => $resends->map(fn (OrderRedelivery $resend) => [
                'id' => $resend->public_id,
                'attempt' => $resend->attempt,
                'charge' => $resend->charge_amount->jsonSerialize(),
                'responsibility_label' => $resend->responsibility?->label(),
                'reason' => $resend->reason,
                'by' => $resend->actor?->name,
                'at' => $resend->created_at->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
