<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\AreaAddress;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The billing address every partner payment is made with, on any gateway.
 *
 * A complete billing address is required before a partner pays online — a
 * package, a renewal, a package change, a wallet top-up, a wholesale order —
 * whichever gateway takes it (EPS will not open a session without one, and
 * every gateway is sent it). It is asked for once, right where the payment is
 * made, kept as the account owner's billing address — the same address the
 * wholesale checkout keeps and {@see ResolvePayerAddress} reads first — and
 * reused for every payment after, never asked again. It is changed under
 * Settings → Billing address. Nothing is ever filled in for the payer.
 *
 * The payer gives Banij's usual address: the street, then District → Area.
 * The division, postcode, country and country code come from the area
 * ({@see AreaAddress}) and are kept with the address, never asked for.
 */
class CollectPayerAddress
{
    /** The fields the payer gives; everything else comes from the area. */
    public const FIELDS = ['line_1', 'area_id'];

    /** What a form shows of the address on file. */
    protected const SHOWN = ['line_1', 'area_id', 'area', 'district'];

    public function __construct(
        protected ResolvePayerAddress $resolver,
        protected SaveCheckoutAddress $addresses,
        protected AreaAddress $areas,
        protected AddressDirectory $directory,
    ) {}

    /**
     * Whether the account still has to give a complete billing address before it can pay.
     */
    public function isNeeded(BusinessAccount $account): bool
    {
        return $this->resolver->billing($account) === null;
    }

    /**
     * What a payment screen needs to decide whether to ask: null when the
     * billing address on file is complete, otherwise the methods it is asked
     * for (all of them) and what the address already has.
     *
     * @param  array<int, string>  $gateways
     * @return array{gateways: list<string>, current: array<string, string|null>, place: array<string, mixed>|null}|null
     */
    public function forCheckout(BusinessAccount $account, array $gateways): ?array
    {
        if (! $this->isNeeded($account)) {
            return null;
        }

        return ['gateways' => array_values($gateways), 'current' => $this->current($account), 'place' => $this->place($account)];
    }

    /**
     * The owner's billing address as it stands, for a form: the street, the
     * area's id, and the area and district it names.
     *
     * @return array<string, string|null>
     */
    public function current(BusinessAccount $account): array
    {
        $billing = $this->billing($account);
        $current = [];

        foreach (self::SHOWN as $field) {
            $value = $billing?->getAttribute($field);
            $current[$field] = is_string($value) && $value !== '' ? $value : null;
        }

        return $current;
    }

    /**
     * Where the address on file is, for the District → Area picker to open on;
     * null when it names no area that is still in the list.
     *
     * @return array{district: array{id: int, source_id: string, name_en: string, name_bn: string}, upazila: null, area: array{id: string, name: array{en: string, bn: string}}}|null
     */
    public function place(BusinessAccount $account): ?array
    {
        $areaId = $this->billing($account)?->area_id;
        $area = is_string($areaId) && $areaId !== '' ? $this->directory->find($areaId) : null;

        if ($area === null) {
            return null;
        }

        $district = $area->district;

        return [
            'district' => ['id' => $district->id, 'source_id' => $district->source_id, 'name_en' => $district->name_en, 'name_bn' => $district->name_bn],
            'upazila' => null,
            'area' => $area->toOption(),
        ];
    }

    protected function billing(BusinessAccount $account): ?UserAddress
    {
        return $account->owner === null
            ? null
            : UserAddress::query()->currentFor($account->owner->id, AddressType::Billing)->first();
    }

    /**
     * Before a payment starts: when the account has no complete billing
     * address, the request must carry one (`address.*`, validated here, a 422
     * otherwise), and it is kept for every payment after. With one on file,
     * nothing is asked and anything sent is ignored.
     *
     * @throws ValidationException
     */
    public function requireFrom(BusinessAccount $account, Request $request): void
    {
        if (! $this->isNeeded($account)) {
            return;
        }

        $this->save($account, $request->validate(self::rules(), [], self::attributes())['address']);
    }

    /**
     * Validation rules for the address, nested under `address`.
     *
     * @return array<string, list<string|Closure>>
     */
    public static function rules(): array
    {
        return [
            'address' => ['required', 'array'],
            'address.line_1' => ['required', 'string', 'max:255'],
            /** `id` of an area from the address list (District → Area). */
            'address.area_id' => ['required', 'string', 'max:80', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || app(AddressDirectory::class)->find($value) === null) {
                    $fail(__('address.errors.area'));
                }
            }],
        ];
    }

    /**
     * The names validation messages use for the address fields.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'address.line_1' => mb_strtolower((string) __('onboarding.checkout.address.line_1')),
            'address.area_id' => mb_strtolower((string) __('address.fields.area')),
        ];
    }

    /**
     * Keep the address as the owner's billing address, with the division,
     * postcode and country its area gives, without losing a contact already
     * saved on it.
     *
     * @param  array<string, mixed>  $fields  `line_1` and `area_id`
     *
     * @throws ValidationException when the area is not in the list
     */
    public function save(BusinessAccount $account, array $fields): void
    {
        $owner = $account->owner;

        if ($owner === null) {
            return;
        }

        $areaId = $fields['area_id'] ?? null;
        $place = is_string($areaId) ? $this->areas->resolve($areaId) : null;

        if ($place === null) {
            throw ValidationException::withMessages(['address.area_id' => __('address.errors.area')]);
        }

        $existing = $this->billing($account);

        $this->addresses->handle($owner, AddressType::Billing, [
            'contact_name' => $existing->contact_name ?? $owner->name,
            'contact_mobile' => $existing->contact_mobile ?? $owner->mobile,
            'line_1' => $fields['line_1'] ?? null,
            'line_2' => $existing?->line_2,
            'area_id' => $place['area_id'],
            'area' => $place['area'],
            'city' => $place['district'],
            'district' => $place['district'],
            'division' => $place['division'],
            'postcode' => $place['postcode'],
            'country_code' => $place['country_code'],
        ]);
    }
}
