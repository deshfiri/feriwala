<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\StorefrontProductOptions;
use App\Domain\Order\Queries\WholesaleProductOptions;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Concerns\ReadsOrderAmendment;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\ConfirmInPlace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Staff correcting an order through an applied revision (D38).
 *
 * Validates what was sent and hands it to the action, which checks each part
 * against its own `order.*` permission, the order's state and the revision the
 * staff saw. A refusal comes back as a form error that says what to do.
 */
class OrderRevisionController extends Controller
{
    use ReadsOrderAmendment;

    /**
     * Who the order is for and where it goes: the customer's contact details,
     * both addresses and the customer's note.
     */
    public function details(Request $request, string $order, ReviseOrderDetails $revise): RedirectResponse
    {
        $actor = $request->user();
        abort_if(! $actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        abort_unless(
            $actor->can('order.edit_customer') || $actor->can('order.edit_address'),
            403,
        );

        $text = ['nullable', 'string', 'max:255'];
        $addressRules = [];

        foreach (['shipping_address', 'billing_address'] as $address) {
            $addressRules[$address] = ['sometimes', 'array'];

            foreach (ReviseOrderDetails::ADDRESS_FIELDS as $field) {
                $addressRules["{$address}.{$field}"] = $text;
            }

            // Chosen District → Area, as at the shop's checkout: only an area that is on.
            $addressRules["{$address}.".ReviseOrderDetails::AREA] = ['nullable', 'string', 'max:80', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && $value !== '' && app(AddressDirectory::class)->find($value) === null) {
                    $fail(__('orders.amend.area_unknown'));
                }
            }];
        }

        $validated = $request->validate([
            'customer' => ['sometimes', 'array'],
            'customer.name' => ['nullable', 'string', 'max:160'],
            'customer.contact_name' => ['nullable', 'string', 'max:160'],
            'customer.business_name' => ['nullable', 'string', 'max:160'],
            'customer.mobile' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'customer.phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'customer.email' => ['nullable', 'email:rfc', 'max:191'],
            ...$addressRules,
            'shipping_address.contact_mobile' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'customer_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:'.ReviseOrderDetails::MINIMUM_REASON, 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'base_revision' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        try {
            $revision = $revise->handle($actor, $record, new OrderDetailsRevision(
                customer: $this->strings($validated['customer'] ?? []),
                shippingAddress: $this->strings($validated['shipping_address'] ?? []),
                billingAddress: $this->strings($validated['billing_address'] ?? []),
                customerNote: $validated['customer_note'] ?? null,
                noteGiven: array_key_exists('customer_note', $validated),
                reason: $validated['reason'],
                internalNote: $validated['internal_note'] ?? null,
                baseRevision: (int) $validated['base_revision'],
                idempotencyKey: $validated['idempotency_key'],
            ));
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }

    /**
     * The Order Details editor's save: every tab in one applied revision.
     */
    public function amend(Request $request, string $order, AmendOrder $amend, AmendWholesaleOrder $wholesale): RedirectResponse
    {
        [$actor, $record] = $this->authorizeEditor($request, $order);
        $amendment = $this->orderAmendment($request, $actor, requireReason: true);

        if ($record->source === OrderSource::ErpWholesale) {
            $this->assertTotalWasSeen($amendment);
        }

        try {
            $revision = ($record->source === OrderSource::ErpWholesale ? $wholesale : $amend)->handle($actor, $record, $amendment);
        } catch (OrderRevisionRefused $refused) {
            // Money is changed only by somebody who confirmed it is them. Nothing
            // was kept: once they have, the same change is sent again.
            if ($refused->refusal === 'confirmation_required' && ! $amendment->passwordConfirmed) {
                ConfirmInPlace::demand($request);
            }

            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }

    /**
     * What saving would do — totals, money, stock and profit — worked out on
     * the server by doing it and rolling it back. Nothing is kept.
     */
    public function preview(Request $request, string $order, AmendOrder $amend, AmendWholesaleOrder $wholesale): JsonResponse
    {
        [$actor, $record] = $this->authorizeEditor($request, $order);

        return response()->json(($record->source === OrderSource::ErpWholesale ? $wholesale : $amend)
            ->preview($actor, $record, $this->orderAmendment($request, $actor, requireReason: false)));
    }

    /**
     * The products the Edit order picker may add: what the order's storefront
     * sells now, at its price now, with its photo and stock — for an order its
     * partner took by hand, any product they may sell (D144); for a wholesale
     * order, what its business may buy now at its wholesale price (D71).
     */
    public function products(Request $request, string $order, StorefrontProductOptions $options, WholesaleProductOptions $wholesale): JsonResponse
    {
        [, $record] = $this->authorizeEditor($request, $order);

        if ($record->source === OrderSource::ErpWholesale) {
            return response()->json(['data' => $wholesale->search($record->businessAccount, (string) $request->query('search', ''))]);
        }

        $website = $record->website_id === null ? null : Website::query()->withManualChannel()->with('businessAccount')->find($record->website_id);

        return response()->json(['data' => $website === null ? [] : $options->forOrder($record, $website, (string) $request->query('search', ''))]);
    }

    /**
     * @return array{0: User, 1: Order}
     */
    protected function authorizeEditor(Request $request, string $order): array
    {
        $actor = $request->user();
        abort_if(! $actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        abort_unless(
            $actor->can('order.edit_customer') || $actor->can('order.edit_address')
                || $actor->can('order.revise_items') || $actor->can('order.revise_financials'),
            403,
        );

        return [$actor, $record];
    }
}
