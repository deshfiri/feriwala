<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\OrderRevision;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A business correcting its own order's details from its panel (D38): who it
 * is for, where it goes and the note — never its items. One request
 * shape for the storefront and the wholesale order page alike; the caller has
 * already found the order through the person's own account and checked they
 * may change it.
 */
trait RevisesOrderDetailsForAccount
{
    /**
     * @param  Closure(User, OrderDetailsRevision): OrderRevision  $save
     */
    protected function reviseDetailsForAccount(Request $request, Closure $save): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $text = ['nullable', 'string', 'max:255'];
        $phone = ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'];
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
            'customer.mobile' => $phone,
            'customer.phone' => $phone,
            'customer.email' => ['nullable', 'email:rfc', 'max:191'],
            ...$addressRules,
            'shipping_address.contact_mobile' => $phone,
            'customer_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:'.ReviseOrderDetails::MINIMUM_REASON, 'max:1000'],
            'base_revision' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        $strings = function (array $values): array {
            $out = [];

            foreach ($values as $key => $value) {
                $out[(string) $key] = is_scalar($value) ? (string) $value : null;
            }

            return $out;
        };

        try {
            $revision = $save($actor, new OrderDetailsRevision(
                customer: $strings($validated['customer'] ?? []),
                shippingAddress: $strings($validated['shipping_address'] ?? []),
                billingAddress: $strings($validated['billing_address'] ?? []),
                customerNote: $validated['customer_note'] ?? null,
                noteGiven: array_key_exists('customer_note', $validated),
                reason: $validated['reason'],
                internalNote: null,
                baseRevision: (int) $validated['base_revision'],
                // Kept apart from staff's keys, so the two can never collide.
                idempotencyKey: 'account-'.$validated['idempotency_key'],
            ));
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }
}
