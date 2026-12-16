<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\KeepLegacyPurchaseStored;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Staff stopping an order and letting it go on, and taking back a
 * cancellation — each returning the order to the step it was at (D50).
 *
 * Every action answers to `transition` on the order, like any other move, and
 * a refusal comes back as the reason field's error, in words.
 */
class OrderHoldController extends Controller
{
    public function hold(Request $request, string $order, HoldOrder $hold): RedirectResponse
    {
        [$actor, $record] = $this->resolve($request, $order);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->attempt(fn () => $hold->handle($record, $actor, $validated['reason']));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.hold.held_toast', ['reference' => $record->reference])]);

        return back();
    }

    public function release(Request $request, string $order, ReleaseOrderHold $release): RedirectResponse
    {
        [$actor, $record] = $this->resolve($request, $order);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $this->attempt(fn () => $release->handle($record, $actor, $validated['reason'] ?? null));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.hold.released_toast', ['reference' => $record->reference])]);

        return back();
    }

    /**
     * An old purchase whose units are the business's own stock already: it ends
     * as Warehoused, with nothing to ship and nothing refunded.
     */
    public function keep(Request $request, string $order, KeepLegacyPurchaseStored $keep): RedirectResponse
    {
        [$actor, $record] = $this->resolve($request, $order);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $keep->handle($record, $validated['reason'] ?? __('orders.keep_warehoused.reason'), $actor);
        } catch (OrderRefused) {
            throw ValidationException::withMessages(['reason' => __('orders.keep_warehoused.refused')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.keep_warehoused.done', ['reference' => $record->reference])]);

        return back();
    }

    public function reinstate(Request $request, string $order, ReinstateCancelledOrder $reinstate): RedirectResponse
    {
        [$actor, $record] = $this->resolve($request, $order);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->attempt(fn () => $reinstate->handle($record, $actor, $validated['reason']));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.reinstate.done', ['reference' => $record->reference])]);

        return back();
    }

    /**
     * @return array{0: User, 1: Order}
     */
    protected function resolve(Request $request, string $order): array
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        $record = Order::query()->where('public_id', $order)->firstOrFail();

        Gate::forUser($actor)->authorize('transition', $record);

        return [$actor, $record];
    }

    protected function attempt(callable $action): void
    {
        try {
            $action();
        } catch (StoreOrderRefused $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }
    }
}
