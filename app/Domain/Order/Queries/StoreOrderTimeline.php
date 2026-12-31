<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\AccountMembership;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\StoreOrderAction;
use App\Domain\Order\Enums\StoreOrderStep;
use App\Domain\Order\Models\Order;
use Illuminate\Database\Eloquent\Model;

/**
 * What a Store Order's page shows: the business sequence, who and when for each
 * step it has passed, the one it is at, and the courier steps after dispatch
 * (D34).
 *
 * Read from the order's own typed histories — nothing here is stored or
 * editable. Payment, cancellation and return are *not* steps of this sequence and
 * are reported beside it, so an exception never pretends a later step happened.
 */
class StoreOrderTimeline
{
    public function __construct(
        protected DispatchGate $gate,
    ) {}

    /**
     * @param  list<int>|null  $namedActorIds  who may be named; null names everyone (Banij staff's own view)
     * @return array{
     *     steps: list<array{key: string, label: string, state: string, at: string|null, by: string|null}>,
     *     next_action: array{key: string, label: string}|null,
     *     booking: array{may_book: bool, has_label: bool},
     *     exception: string|null,
     *     cancelled: bool,
     *     payment: string|null
     * }
     */
    public function for(Order $order, ?array $namedActorIds = null): array
    {
        $order->loadMissing(['statusHistory.changedBy', 'courierStatusHistory.changedBy', 'deliveryStatusHistory.changedBy', 'payment']);

        $reached = [];

        foreach ($order->statusHistory->sortBy('id') as $change) {
            $step = StoreOrderStep::for($change->new_status);

            if ($step !== null) {
                $reached[$step->value] ??= $this->mark($change->changed_at->toIso8601String(), $this->nameOf($change, $namedActorIds), $change->source->value);
            }

            if ($change->new_status === OrderStatus::Paid) {
                $reached['confirmed'] ??= $this->mark($change->changed_at->toIso8601String(), null, $change->source->value);
            }
        }

        // Delivered as the courier reported it counts, even before the order's
        // own status catches up.
        $delivered = $order->deliveryStatusHistory->sortBy('id')
            ->first(fn ($change) => $change->new_status === OrderDeliveryStatus::Delivered);

        if ($delivered !== null) {
            $reached['delivered'] ??= $this->mark($delivered->changed_at->toIso8601String(), $this->nameOf($delivered, $namedActorIds), $delivered->source->value);
        }

        $courier = $this->courierSteps($order, $namedActorIds);
        $cancelled = in_array($order->status, [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded, OrderStatus::PartiallyRefunded], true)
            && $order->cancelled_at !== null;

        // The seven stages everybody sees (D50), dated from history where it has a row.
        $by = fn (?array $mark): ?array => $mark === null ? null : [
            'at' => $mark['at'],
            'by' => $mark['by'] ?? (string) __('store_orders.by.'.($mark['source'] === 'staff' ? 'staff' : 'system')),
        ];
        $steps = StageSteps::for($order, [
            'pending' => $by($reached['pending'] ?? null) ?? ['at' => $order->placed_at->toIso8601String(), 'by' => null],
            'confirmed' => $by($reached['confirmed'] ?? null),
            'processing' => $by($reached['processing'] ?? null),
            'packed' => $by($reached['packed'] ?? null),
            'shipped' => $by($reached['dispatched'] ?? null),
            'out_for_delivery' => $by($courier['out_for_delivery'][1] ?? null),
            'delivered' => $by($reached['delivered'] ?? $reached['completed'] ?? null),
        ]);

        // The first step not yet reached after the last reached one is the one
        // in progress, when nothing marks itself current.
        $next = $cancelled ? null : StoreOrderAction::nextFor($order->status);

        return [
            'steps' => $steps,
            'next_action' => $next === null ? null : ['key' => $next->value, 'label' => $next->label()],
            // What the Processing checklist reads (D50): may the courier be booked yet, and is the label on.
            'booking' => ['may_book' => $this->gate->mayBook($order), 'has_label' => $this->gate->hasLabel($order)],
            'exception' => $this->exception($order),
            'cancelled' => $cancelled,
            'payment' => $order->payment?->status->value,
        ];
    }

    /**
     * The same timeline as the Partner sees it: a member of their own business is
     * named; a Banij staff member never is, and shows only as "Banij staff".
     *
     * @return array{
     *     steps: list<array{key: string, label: string, state: string, at: string|null, by: string|null}>,
     *     next_action: array{key: string, label: string}|null,
     *     booking: array{may_book: bool, has_label: bool},
     *     exception: string|null,
     *     cancelled: bool,
     *     payment: string|null
     * }
     */
    public function forPartner(Order $order): array
    {
        /** @var list<int> $members */
        $members = AccountMembership::query()
            ->where('business_account_id', $order->business_account_id)
            ->pluck('user_id')
            ->map(fn (mixed $id) => (int) $id)
            ->values()
            ->all();

        return $this->for($order, $members);
    }

    /**
     * Who made a change, when the reader may know.
     *
     * @param  list<int>|null  $namedActorIds
     */
    protected function nameOf(Model $change, ?array $namedActorIds): ?string
    {
        $changedBy = $change->getAttribute('changed_by');

        if ($namedActorIds !== null && ! in_array((int) $changedBy, $namedActorIds, true)) {
            return null;
        }

        $actor = $change->getRelationValue('changedBy');

        return $actor === null ? null : (string) $actor->getAttribute('name');
    }

    /**
     * @return array{at: string, by: string|null, source: string}
     */
    protected function mark(string $at, ?string $by, string $source): array
    {
        return ['at' => $at, 'by' => $by, 'source' => $source];
    }

    /**
     * The courier and delivery steps reached so far, from their own histories.
     *
     * @param  list<int>|null  $namedActorIds
     * @return array<string, array{0: string, 1: array{at: string, by: string|null, source: string}|null}>
     */
    protected function courierSteps(Order $order, ?array $namedActorIds): array
    {
        $found = ['courier_booked' => null, 'picked_up' => null, 'in_transit' => null, 'out_for_delivery' => null];

        foreach ($order->courierStatusHistory->sortBy('id') as $change) {
            $key = match ($change->new_status) {
                OrderCourierStatus::Assigned, OrderCourierStatus::PickupRequested => 'courier_booked',
                OrderCourierStatus::PickedUp => 'picked_up',
                OrderCourierStatus::InTransit => 'in_transit',
                default => null,
            };

            if ($key !== null) {
                $found[$key] ??= $this->mark($change->changed_at->toIso8601String(), $this->nameOf($change, $namedActorIds), $change->source->value);
            }
        }

        foreach ($order->deliveryStatusHistory->sortBy('id') as $change) {
            $key = match ($change->new_status) {
                OrderDeliveryStatus::InTransit => 'in_transit',
                OrderDeliveryStatus::OutForDelivery => 'out_for_delivery',
                default => null,
            };

            if ($key !== null) {
                $found[$key] ??= $this->mark($change->changed_at->toIso8601String(), $this->nameOf($change, $namedActorIds), $change->source->value);
            }
        }

        $labels = ['courier_booked' => 'Courier Booked', 'picked_up' => 'Picked Up', 'in_transit' => 'In Transit', 'out_for_delivery' => 'Out for Delivery'];
        $steps = [];

        foreach ($labels as $key => $label) {
            $steps[$key] = [__('store_orders.courier.'.$key), $found[$key]];
        }

        return $steps;
    }

    /**
     * An exception to the sequence, named — never shown as progress.
     */
    protected function exception(Order $order): ?string
    {
        return match (true) {
            $order->cameBackUndelivered() => 'returned_to_origin',
            $order->status === OrderStatus::DeliveryFailed || $order->courier_status === OrderCourierStatus::FailedDelivery || $order->shownDeliveryStatus() === OrderDeliveryStatus::FailedDelivery => 'delivery_failed',
            $order->courier_status === OrderCourierStatus::ReturnedToOrigin => 'returned_to_origin',
            $order->status === OrderStatus::OnHold => 'on_hold',
            in_array($order->status, [OrderStatus::ReturnRequested, OrderStatus::ReturnApproved, OrderStatus::Returning, OrderStatus::Returned], true) => 'return',
            default => null,
        };
    }
}
