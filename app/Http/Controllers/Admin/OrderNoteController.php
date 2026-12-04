<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Actions\AddOrderNote;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderNote;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Staff notes on an order (P6-7), left from the order list's side drawer.
 *
 * Writing one is `order.edit` — the same as acting on the order — and answers
 * with the note as written, for the drawer to show without reloading the list.
 */
class OrderNoteController extends Controller
{
    public function store(Request $request, string $order, AddOrderNote $add): JsonResponse
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.OrderNote::MAX_LENGTH],
        ]);

        $note = $add->handle($record, $actor, $validated['body']);

        return response()->json([
            'note' => [
                'id' => $note->public_id,
                'body' => $note->body,
                'author' => $actor->name,
                'at' => $note->created_at->toIso8601String(),
            ],
        ], 201);
    }
}
