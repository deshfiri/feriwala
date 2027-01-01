<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\UndeliveredOrderQueue;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Orders → Undelivered (D56): every order that did not reach its
 * customer, by where it stands — waiting for a decision, sent again, refund
 * requested, refunded. Each row opens the order, where staff act on it.
 */
class UndeliveredOrderController extends Controller
{
    public function index(Request $request, UndeliveredOrderQueue $queue): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $state = $request->string('state')->toString();
        $state = in_array($state, UndeliveredOrderQueue::STATES, true) ? $state : 'open';
        $payment = $request->string('payment')->toString();
        $filters = [
            'partner' => $request->string('partner')->toString() ?: null,
            'store' => $request->string('store')->toString() ?: null,
            'payment' => in_array($payment, UndeliveredOrderQueue::PAYMENTS, true) ? $payment : null,
        ];
        $result = $queue->handle($state, trim($request->string('search')->toString()), $filters);

        return Inertia::render('admin/orders/undelivered', [
            'orders' => $result['rows'],
            'counts' => $result['counts'],
            'filters' => ['state' => $state, ...$filters],
            'options' => fn () => $queue->filterOptions(),
        ]);
    }
}
