<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\AdvanceOrderStep;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Models\Order;

/**
 * The steps of an order that is not a storefront order, in the shape a
 * storefront order's are shown in ({@see StoreOrderTimeline}): each step it has
 * passed with when and by whom, the one it is at, and the one button that takes
 * it on (D48). Read from the order's own track histories.
 */
class OrderSteps
{
    /**
     * @return array{
     *     steps: list<array{key: string, label: string, state: string, at: string|null, by: string|null}>,
     *     next_action: array{key: string, label: string}|null,
     *     exception: string|null,
     *     cancelled: bool,
     *     payment: string|null
     * }
     */
    public function for(Order $order): array
    {
        $order->loadMissing(['fulfillmentStatusHistory.changedBy', 'deliveryStatusHistory.changedBy', 'payment']);

        $cancelled = $order->status === OrderStatus::Cancelled
            || $order->fulfillment_status === OrderFulfillmentStatus::Cancelled
            || $order->delivery_status === OrderDeliveryStatus::Cancelled;
        $next = $cancelled ? null : AdvanceOrderStep::nextFor($order);
        $marks = ['pending' => ['at' => $order->placed_at->toIso8601String(), 'by' => null]];
        $labels = ['pending' => __('store_orders.steps.pending')];

        foreach (OrderStepAction::cases() as $action) {
            $marks[$action->step()] = $this->reachedAt($order, $action);
            $labels[$action->step()] = $this->label($action);
        }

        // Where the order is: the last step it has reached.
        $current = array_key_last(array_filter($marks));
        $steps = [];

        foreach ($marks as $key => $mark) {
            $steps[] = $this->step($key, $labels[$key], $mark, ! $cancelled && $key === $current);
        }

        return [
            'steps' => $steps,
            'next_action' => $next === null ? null : ['key' => $next->value, 'label' => $next->label()],
            'exception' => $this->exception($order),
            'cancelled' => $cancelled,
            'payment' => $order->payment?->status->value,
        ];
    }

    protected function label(OrderStepAction $action): string
    {
        return $action === OrderStepAction::OutForDelivery
            ? __('store_orders.courier.out_for_delivery')
            : __('store_orders.steps.'.$action->step());
    }

    /**
     * When the track first reached the action's goal or beyond, and who moved it.
     *
     * @return array{at: string|null, by: string|null}|null
     */
    protected function reachedAt(Order $order, OrderStepAction $action): ?array
    {
        $history = $action->isDelivery() ? $order->deliveryStatusHistory : $order->fulfillmentStatusHistory;
        $goal = OrderStepAction::position($action->goal());

        foreach ($history->sortBy('id') as $change) {
            $at = OrderStepAction::position($change->new_status);

            if ($at !== null && $at >= $goal) {
                return ['at' => $change->changed_at->toIso8601String(), 'by' => $change->changedBy->name ?? (string) __('store_orders.by.system')];
            }
        }

        // Reached without a history row (data from before the tracks were kept).
        return AdvanceOrderStep::reached($order, $action) ? ['at' => null, 'by' => null] : null;
    }

    /**
     * @param  array{at: string|null, by: string|null}|null  $mark
     * @return array{key: string, label: string, state: string, at: string|null, by: string|null}
     */
    protected function step(string $key, string $label, ?array $mark, bool $current): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'state' => $current ? 'current' : ($mark !== null ? 'done' : 'upcoming'),
            'at' => $mark['at'] ?? null,
            'by' => $mark['by'] ?? null,
        ];
    }

    protected function exception(Order $order): ?string
    {
        return match (true) {
            $order->delivery_status === OrderDeliveryStatus::FailedDelivery => 'delivery_failed',
            in_array($order->delivery_status, [OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned], true) => 'return',
            $order->fulfillment_status === OrderFulfillmentStatus::OnHold || $order->delivery_status === OrderDeliveryStatus::OnHold => 'on_hold',
            default => null,
        };
    }
}
