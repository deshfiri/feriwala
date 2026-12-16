<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Reads one Edit order save or preview from the request: the customer, the
 * addresses, the note, the lines with their prices, the discount and the
 * delivery charge, with the reason. Banij staff's editor and the business's
 * own editor send the same shape, so both are read the same way; what each
 * may change is the {@see AmendOrder}'s to decide.
 */
trait ReadsOrderAmendment
{
    protected function orderAmendment(Request $request, User $actor, bool $requireReason, bool $byAccount = false): OrderAmendment
    {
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

        $amount = ['nullable', 'string', 'max:20', 'regex:/^\d+(\.\d{1,2})?$/'];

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
            'lines' => ['sometimes', 'nullable', 'array', 'max:100'],
            'lines.*.id' => ['nullable', 'string', 'max:26'],
            'lines.*.sku' => ['nullable', 'string', 'max:64'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'lines.*.unit_price' => $amount,
            'discount' => $amount,
            'delivery' => $amount,
            // A wholesale order's one additional charge, and what it is for (D71).
            'extra_charge' => $amount,
            'extra_charge_label' => ['nullable', 'string', 'max:80'],
            // The total the preview showed: never used as a price, only to notice it moved.
            'expected_total' => $amount,
            'reason' => $requireReason
                ? ['required', 'string', 'min:'.ReviseOrderDetails::MINIMUM_REASON, 'max:1000']
                : ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'password' => ['nullable', 'string', 'max:255'],
            'base_revision' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        $passwordConfirmed = time() - (int) $request->session()->get('auth.password_confirmed_at', 0) < (int) config('auth.password_timeout', 10800);

        if (! $byAccount && ! $passwordConfirmed && $requireReason && filled($validated['password'] ?? null)) {
            if (! Hash::check((string) $validated['password'], (string) $actor->getAuthPassword())) {
                throw ValidationException::withMessages(['password' => __('auth.password')]);
            }

            $request->session()->put('auth.password_confirmed_at', time());
            $passwordConfirmed = true;
        }

        return new OrderAmendment(
            details: new OrderDetailsRevision(
                customer: $this->strings($validated['customer'] ?? []),
                shippingAddress: $this->strings($validated['shipping_address'] ?? []),
                billingAddress: $this->strings($validated['billing_address'] ?? []),
                customerNote: $validated['customer_note'] ?? null,
                noteGiven: array_key_exists('customer_note', $validated),
                reason: (string) ($validated['reason'] ?? ''),
                internalNote: $validated['internal_note'] ?? null,
                baseRevision: (int) $validated['base_revision'],
                idempotencyKey: $validated['idempotency_key'],
            ),
            lines: array_key_exists('lines', $validated) && is_array($validated['lines'])
                ? array_values(array_map(fn (array $line) => [
                    'id' => isset($line['id']) ? (string) $line['id'] : null,
                    'sku' => isset($line['sku']) ? (string) $line['sku'] : null,
                    'quantity' => (int) $line['quantity'],
                    'unit_price' => isset($line['unit_price']) ? (string) $line['unit_price'] : null,
                ], $validated['lines']))
                : null,
            discount: $validated['discount'] ?? null,
            delivery: $validated['delivery'] ?? null,
            passwordConfirmed: $passwordConfirmed,
            twoFactorEnabled: $actor->hasEnabledTwoFactorAuthentication(),
            extraCharge: $validated['extra_charge'] ?? null,
            extraChargeLabel: $validated['extra_charge_label'] ?? null,
            expectedTotal: $validated['expected_total'] ?? null,
        );
    }

    /**
     * Saving a change to a paid wholesale order moves money at once (D71), so it
     * is only taken with the total the person was shown: one sent before the
     * preview answered is refused, and nothing moves.
     *
     * @throws ValidationException
     */
    protected function assertTotalWasSeen(OrderAmendment $amendment): void
    {
        if ($amendment->changesMoney() && $amendment->expectedTotal === null) {
            throw ValidationException::withMessages(['lines' => __('orders.revision.refused.change_unseen')]);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|null>
     */
    protected function strings(array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            $strings[(string) $key] = is_scalar($value) ? (string) $value : null;
        }

        return $strings;
    }
}
