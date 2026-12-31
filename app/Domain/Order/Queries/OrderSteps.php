<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\AdvanceOrderStep;
use App\Domain\Order\DispatchGate;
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
    public function __construct(
        protected DispatchGate $gate,
    ) {}

    /**
     * @return array{
     *     steps: list<array{key: string, label: string, state: string, at: string|null, by: string|null}>,
     *     next_action: array{key: string, label: string}|null,
     *     booking: array{may_book: bool, has_label: bool},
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
        // The seven stages everybody sees (D50), dated from the tracks' history where it has a row.
        $stages = [
            'confirmed' => OrderStepAction::Confirm,
            'processing' => OrderStepAction::StartProcessing,
            'packed' => OrderStepAction::MarkPacked,
            'shipped' => OrderStepAction::Dispatch,
            'out_for_delivery' => OrderStepAction::OutForDelivery,
            'delivered' => OrderStepAction::MarkDelivered,
        ];
        $marks = ['pending' => ['at' => $order->placed_at->toIso8601String(), 'by' => null]];

        foreach ($stages as $stage => $action) {
            $marks[$stage] = $this->reachedAt($order, $action);
        }

        $steps = StageSteps::for($order, $marks);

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

    protected function exception(Order $order): ?string
    {
        return match (true) {
            $order->cameBackUndelivered() => 'returned_to_origin',
            $order->shownDeliveryStatus() === OrderDeliveryStatus::FailedDelivery => 'delivery_failed',
            in_array($order->delivery_status, [OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned], true) => 'return',
            $order->fulfillment_status === OrderFulfillmentStatus::OnHold || $order->delivery_status === OrderDeliveryStatus::OnHold => 'on_hold',
            default => null,
        };
    }
}
