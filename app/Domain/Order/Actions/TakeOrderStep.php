<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Enums\StoreOrderAction;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;

/**
 * One named step on any order, whatever its kind — what a bulk update and the
 * scan station both ask for.
 *
 * A storefront order takes the step through its own workflow (D34,
 * {@see AdvanceStoreOrder}); every other order through {@see AdvanceOrderStep}
 * (D48). Each keeps its own row lock, rules, history, stock and money
 * consequences: nothing here moves a status itself. Taking a step the order has
 * already taken is answered "unchanged", never a second move.
 */
class TakeOrderStep
{
    public function __construct(
        protected AdvanceStoreOrder $store,
        protected AdvanceOrderStep $steps,
    ) {}

    /**
     * @return bool whether this call moved the order
     *
     * @throws StoreOrderRefused
     */
    public function handle(Order $order, OrderStepAction $step, User $actor, ?string $note = null): bool
    {
        if ($order->source !== OrderSource::Website) {
            return $this->steps->handle($order, $step, $actor, $note);
        }

        // After dispatch a storefront order follows its courier, not a click.
        $action = StoreOrderAction::tryFrom($step->value)
            ?? throw new StoreOrderRefused(__('orders.admin.bulk.not_for_store_orders', ['step' => $step->label()]));

        [, $moved] = $this->store->handle($order, $action, $actor, $note);

        return $moved;
    }

    /**
     * The step this order would take next, in the same names for every kind.
     */
    public static function nextFor(Order $order): ?OrderStepAction
    {
        if ($order->source !== OrderSource::Website) {
            return AdvanceOrderStep::nextFor($order);
        }

        $next = StoreOrderAction::nextFor($order->status);

        return $next === null ? null : OrderStepAction::from($next->value);
    }
}
