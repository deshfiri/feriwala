<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Actions\LogCustomerContact;
use App\Domain\Order\Enums\ContactChannel;
use App\Domain\Order\Enums\ContactOutcome;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderCustomerContact;
use App\Domain\Order\Queries\OrderCustomerContactLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The customer contact log on an order (D59), from its page or the list's
 * drawer. Logging is `order.edit` — the same as a staff note — and answers with
 * the entry as written, so the panel shows it without a reload.
 */
class OrderCustomerContactController extends Controller
{
    public function store(Request $request, string $order, LogCustomerContact $log): JsonResponse
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'channel' => ['required', Rule::enum(ContactChannel::class)],
            'direction' => ['required', Rule::in(OrderCustomerContact::DIRECTIONS)],
            'outcome' => ['required', Rule::enum(ContactOutcome::class)],
            'summary' => [
                Rule::requiredIf($request->input('outcome') === ContactOutcome::Reached->value),
                'nullable', 'string', 'max:'.OrderCustomerContact::SUMMARY_MAX,
            ],
            'next_step' => ['nullable', 'string', 'max:'.OrderCustomerContact::NEXT_STEP_MAX],
            'follow_up_at' => ['nullable', 'date', 'after:now'],
        ]);

        try {
            $contact = $log->handle(
                $record,
                $actor,
                ContactChannel::from($validated['channel']),
                $validated['direction'],
                ContactOutcome::from($validated['outcome']),
                $validated['summary'] ?? null,
                $validated['next_step'] ?? null,
                filled($validated['follow_up_at'] ?? null) ? CarbonImmutable::parse($validated['follow_up_at']) : null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['summary' => $exception->getMessage()]);
        }

        $contact->setRelation('author', $actor);

        return response()->json(['contact' => OrderCustomerContactLog::entry($contact)], 201);
    }
}
