<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Models\Order;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Admin → Order → an undelivered order (D56): send it again, or open the
 * customer's refund when they asked for their money back. Both are staff
 * decisions; neither happens by itself.
 */
class OrderUndeliveredController extends Controller
{
    public function resend(Request $request, string $order, ResendUndeliveredOrder $resend): RedirectResponse
    {
        [$actor, $record] = $this->authorized($request, $order);

        $validated = $request->validate([
            'charge' => ['required', new DecimalAmountRule],
            'responsibility' => ['nullable', Rule::enum(ChargeResponsibility::class)],
            'split' => ['nullable', 'array'],
            'split.*' => ['nullable', new DecimalAmountRule],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $currency = Currency::from($record->currency_code);
        $split = [];

        foreach ((array) ($validated['split'] ?? []) as $party => $value) {
            if (ChargeParty::tryFrom((string) $party) !== null && $value !== null && $value !== '') {
                $split[(string) $party] = DecimalAmount::parse((string) $value, $currency);
            }
        }

        try {
            $resend->handle(
                actor: $actor,
                order: $record,
                charge: DecimalAmount::parse((string) $validated['charge'], $currency),
                responsibility: isset($validated['responsibility']) ? ChargeResponsibility::from($validated['responsibility']) : null,
                split: $split,
                reason: (string) $validated['reason'],
            );
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['resend' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('undelivered.resent')]);

        return back();
    }

    public function refund(Request $request, string $order, RequestUndeliveredRefund $refund): RedirectResponse
    {
        [$actor, $record] = $this->authorized($request, $order);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $refund->handle($actor, $record, (string) $validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['refund' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('undelivered.refund_requested')]);

        return back();
    }

    /**
     * @return array{0: User, 1: Order}
     */
    protected function authorized(Request $request, string $order): array
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();
        Gate::forUser($actor)->authorize('transition', $record);

        return [$actor, $record];
    }
}
