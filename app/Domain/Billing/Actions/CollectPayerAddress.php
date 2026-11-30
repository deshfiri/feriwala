<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;

/**
 * The billing address a checkout asks for when the chosen gateway needs one and
 * none is on file.
 *
 * EPS will not open a session without the payer's postal address, and a new
 * Partner pays for their package before onboarding has asked where they live
 * (D39: payment comes before personal details). So the checkout asks for it,
 * right where it is needed, and keeps it as the owner's billing address — the
 * same address {@see ResolvePayerAddress} already reads. Nothing is ever filled
 * in for them.
 */
class CollectPayerAddress
{
    /** The fields the checkout asks for; the country is Bangladesh. */
    public const FIELDS = ['line_1', 'area', 'city', 'district', 'postcode'];

    public function __construct(
        protected ResolvePayerAddress $resolver,
        protected SaveCheckoutAddress $addresses,
    ) {}

    /**
     * Whether paying through this gateway needs an address the account does not have yet.
     */
    public function isNeeded(BusinessAccount $account, string $gateway): bool
    {
        return PreparePaymentAttempt::needsPayerAddress($gateway)
            && $this->resolver->handle($account) === null;
    }

    /**
     * What the checkout screen needs to decide whether to ask.
     *
     * @param  list<string>  $gateways
     * @return array{gateways: list<string>, current: array<string, string|null>}|null
     */
    public function forCheckout(BusinessAccount $account, array $gateways): ?array
    {
        $needing = array_values(array_filter($gateways, PreparePaymentAttempt::needsPayerAddress(...)));

        if ($needing === [] || $this->resolver->handle($account) !== null) {
            return null;
        }

        $billing = $account->owner === null
            ? null
            : UserAddress::query()->currentFor($account->owner->id, AddressType::Billing)->first();

        $current = [];

        foreach (self::FIELDS as $field) {
            $current[$field] = $billing?->getAttribute($field);
        }

        return ['gateways' => $needing, 'current' => $current];
    }

    /**
     * Validation rules for the address, nested under `address`.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'address' => ['required', 'array'],
            'address.line_1' => ['required', 'string', 'max:255'],
            'address.area' => ['nullable', 'string', 'max:255'],
            'address.city' => ['required', 'string', 'max:255'],
            'address.district' => ['required', 'string', 'max:255'],
            'address.postcode' => ['required', 'string', 'regex:/^\d{4}$/'],
        ];
    }

    /**
     * The names validation messages use for the address fields.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = [];

        foreach (self::FIELDS as $field) {
            $names["address.{$field}"] = mb_strtolower((string) __("onboarding.checkout.address.{$field}"));
        }

        return $names;
    }

    /**
     * Keep the address as the owner's billing address, without losing a
     * contact already saved on it.
     *
     * @param  array<string, mixed>  $fields
     */
    public function save(BusinessAccount $account, array $fields): void
    {
        $owner = $account->owner;

        if ($owner === null) {
            return;
        }

        $existing = UserAddress::query()->currentFor($owner->id, AddressType::Billing)->first();

        $this->addresses->handle($owner, AddressType::Billing, [
            'contact_name' => $existing?->contact_name ?? $owner->name,
            'contact_mobile' => $existing?->contact_mobile ?? $owner->mobile,
            'line_2' => $existing?->line_2,
            ...array_intersect_key($fields, array_flip(self::FIELDS)),
        ]);
    }
}
