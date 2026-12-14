<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Take an order that is not a storefront order one named step on (D48).
 *
 * The step is walked along its track's usual path through the same track moves
 * staff could make one by one — {@see AdvanceOrderFulfilmentStatus} and
 * {@see AdvanceOrderDeliveryStatus} — so each keeps its own rules, history,
 * audit entry and consequences (Delivered settles supplier payables, the
 * delivery success fee and the reseller's delivered half). All of one step is
 * one transaction: a refusal half way leaves the order as it was.
 *
 * Only the next step may be taken, and taking it again is answered with the
 * order as it stands.
 */
class AdvanceOrderStep
{
    public function __construct(
        protected AdvanceOrderFulfilmentStatus $fulfilment,
        protected AdvanceOrderDeliveryStatus $delivery,
        protected DatabaseManager $database,
        protected DispatchGate $gate,
    ) {}

    /**
     * @return bool whether this call moved the order
     *
     * @throws StoreOrderRefused
     */
    public function handle(Order $order, OrderStepAction $action, User $actor, ?string $note = null): bool
    {
        if ($order->source === OrderSource::Website) {
            throw new StoreOrderRefused(__('store_orders.refused.use_actions'));
        }

        return $this->database->transaction(function () use ($order, $action, $actor, $note) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $next = self::nextFor($locked);

            // "Start packing" from an older screen is taken as the packing it now belongs to (D50).
            if ($action === OrderStepAction::StartPacking && $next === OrderStepAction::MarkPacked) {
                $action = OrderStepAction::MarkPacked;
            }

            if ($next !== $action) {
                if (self::reached($locked, $action)) {
                    return false;
                }

                throw StoreOrderRefused::wrongStep($action->label(), $locked->status->value);
            }

            // Nothing moves into Processing, is packed, or leaves without its booked, labelled parcel (D50).
            if (in_array($action, [OrderStepAction::StartProcessing, OrderStepAction::MarkPacked, OrderStepAction::Dispatch], true) && ! $this->gate->hasLabel($locked)) {
                throw StoreOrderRefused::labelFirst();
            }

            try {
                // Goods leave packed: the fulfilment that made them is done.
                if ($action === OrderStepAction::Dispatch && $locked->fulfillment_status === OrderFulfillmentStatus::ReadyForDispatch) {
                    $this->fulfilment->handle($locked, OrderFulfillmentStatus::Fulfilled, $actor, $note);
                    $locked->refresh();
                }

                foreach (self::walk($locked, $action) as $status) {
                    $status instanceof OrderDeliveryStatus
                        ? $this->delivery->handle($locked, $status, $actor, $note)
                        : $this->fulfilment->handle($locked, $status, $actor, $note);
                    $locked->refresh();
                }
            } catch (InvalidArgumentException|IllegalStateTransition $refused) {
                throw new StoreOrderRefused($refused->getMessage());
            }

            return true;
        });
    }

    /**
     * The step that comes next for this order; null at the end, or while
     * something off the usual path (a hold, a cancellation, a failure) stands.
     */
    public static function nextFor(Order $order): ?OrderStepAction
    {
        // A purchase kept at Banij Warehouse is never processed or shipped: it is
        // the Partner's own stock, Stored (D34, amended 2026-12-14).
        if ($order->source === OrderSource::Website || $order->wholesale_destination?->storesStock() === true) {
            return null;
        }

        foreach (OrderStepAction::cases() as $action) {
            // Packing is part of Processing (D50): "Mark packed" follows straight on.
            // A step whose stage the order already stands at, or past, is not its
            // next one, whatever the fulfilment track says (2026-12-14): a paid
            // order is Confirmed, so it never offers "Move to Confirmed".
            if ($action === OrderStepAction::StartPacking || self::reached($order, $action) || self::stageReached($order, $action)) {
                continue;
            }

            $current = $action->isDelivery() ? $order->delivery_status : $order->fulfillment_status;

            // Delivery waits for packed goods; anything off the path waits for a person.
            if (OrderStepAction::position($current) === null
                || ($action->isDelivery() && ! $order->fulfillment_status->isReadyForDispatch())) {
                return null;
            }

            return self::walk($order, $action) === [] ? null : $action;
        }

        return null;
    }

    /**
     * Whether the order's stage (D50) already stands at the step's own stage or
     * further along the way; false for a stage off the way (on hold, cancelled).
     */
    public static function stageReached(Order $order, OrderStepAction $action): bool
    {
        $way = [OrderStage::Pending, OrderStage::Confirmed, OrderStage::Processing, OrderStage::Packed, OrderStage::Shipped, OrderStage::OutForDelivery, OrderStage::Delivered];
        $target = match ($action) {
            OrderStepAction::Confirm => OrderStage::Confirmed,
            OrderStepAction::StartProcessing, OrderStepAction::StartPacking => OrderStage::Processing,
            OrderStepAction::MarkPacked => OrderStage::Packed,
            OrderStepAction::Dispatch => OrderStage::Shipped,
            OrderStepAction::OutForDelivery => OrderStage::OutForDelivery,
            OrderStepAction::MarkDelivered => OrderStage::Delivered,
        };
        $at = array_search($order->stage, $way, true);

        return $at !== false && $at >= array_search($target, $way, true);
    }

    public static function reached(Order $order, OrderStepAction $action): bool
    {
        $current = $action->isDelivery() ? $order->delivery_status : $order->fulfillment_status;
        $at = OrderStepAction::position($current);

        return $at !== null && $at >= OrderStepAction::position($action->goal());
    }

    /**
     * The moves that take the track from where it is to the action's goal, each
     * as far along the path as one move may go.
     *
     * @return list<OrderFulfillmentStatus|OrderDeliveryStatus> empty when there is no way
     */
    protected static function walk(Order $order, OrderStepAction $action): array
    {
        $delivery = $action->isDelivery();
        $current = $delivery ? $order->delivery_status : $order->fulfillment_status;
        $goal = OrderStepAction::position($action->goal());
        $path = OrderStepAction::path($delivery);
        $moves = [];

        while (($at = OrderStepAction::position($current)) !== null && $at < $goal) {
            $allowed = array_map(fn ($status) => $status->value, $current->transitionsTo());
            $furthest = null;

            for ($index = $goal; $index > $at; $index--) {
                if (in_array($path[$index], $allowed, true)) {
                    $furthest = $delivery ? OrderDeliveryStatus::from($path[$index]) : OrderFulfillmentStatus::from($path[$index]);

                    break;
                }
            }

            if ($furthest === null) {
                return [];
            }

            $moves[] = $current = $furthest;
        }

        return $moves;
    }
}
