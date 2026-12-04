<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\FindOrderByScan;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The order list's search box as a scanner: a code scanned off an invoice or
 * a shipping label (or typed) and Enter. An exact order reference, shop order
 * number, tracking id or consignment id names the order, and the list opens
 * it. Anything else, or a code several orders share, is left to the search.
 *
 * Reads only: nothing here moves an order.
 */
class OrderLookupController extends Controller
{
    public function __invoke(Request $request, FindOrderByScan $find): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:'.FindOrderByScan::MAX_LENGTH],
        ]);

        $orders = $find->find((string) $validated['code']);
        $order = $orders->count() === 1 ? $orders->first() : null;

        return new JsonResponse([
            'order' => $order === null ? null : ['id' => $order->public_id, 'reference' => $order->reference],
            'matches' => $orders->count(),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }
}
