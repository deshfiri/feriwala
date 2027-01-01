<?php

namespace App\Domain\Supplier;

use App\Domain\Supplier\Enums\SupplierBusinessType;
use App\Domain\Supplier\Models\Supplier;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What a Supplier's personal and business profile may hold, in one place, for
 * staff creating an account, staff editing one and drafts alike.
 *
 * Phone numbers are typed as a country plus a number and resolved here to
 * E.164 by the one phone service every other Banij form uses
 * ({@see InternationalMobile}); a number that cannot be resolved stays as
 * typed so the rule below refuses it instead of storing a guess.
 */
class SupplierProfile
{
    /** Phone fields and the form field naming their country. */
    public const PHONES = [
        'mobile' => 'mobile_country',
        'alternative_mobile' => 'alternative_mobile_country',
        'business_phone' => 'business_phone_country',
    ];

    /** Every profile column staff may set. */
    public const FIELDS = [
        'contact_person_name', 'email', 'mobile', 'alternative_mobile',
        'identity_document_type', 'identity_document_number', 'personal_address',
        'business_name', 'business_type', 'business_registration_number', 'trade_licence_number',
        'business_address', 'warehouse_address', 'business_phone', 'business_email', 'website_url',
        'tax_identification_number', 'business_description', 'country_code',
    ];

    /** What a Supplier keeps up to date from its own panel (D165). */
    public const OWN_FIELDS = [
        'contact_person_name', 'alternative_mobile', 'personal_address',
        'business_phone', 'business_email', 'website_url', 'business_description',
        'business_address', 'warehouse_address',
    ];

    protected const E164 = 'regex:/^\+[1-9][0-9]{7,14}$/';

    public function __construct(
        protected InternationalMobile $mobiles,
        protected Countries $countries,
    ) {}

    /**
     * Trimmed, empty strings as null, emails lower-cased, phones in E.164. A
     * business phone or email that is the sign-in one is none of its own: the
     * sign-in one is used, and followed when it changes (D165).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalise(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $value = trim($value);
                $input[$key] = $value === '' ? null : $value;
            }
        }

        foreach (['email', 'business_email'] as $key) {
            if (is_string($input[$key] ?? null)) {
                $input[$key] = Str::lower($input[$key]);
            }
        }

        if (is_string($input['country_code'] ?? null)) {
            $input['country_code'] = Str::upper($input['country_code']);
        }

        if (is_string($input['website_url'] ?? null) && ! preg_match('#^https?://#i', $input['website_url'])) {
            $input['website_url'] = 'https://'.$input['website_url'];
        }

        foreach (self::PHONES as $field => $countryField) {
            if (! is_string($input[$field] ?? null)) {
                continue;
            }

            $country = is_string($input[$countryField] ?? null) ? $input[$countryField] : null;
            $input[$field] = $this->mobiles->read($input[$field], $country, (string) ($input['country_code'] ?? 'BD')) ?? $input[$field];
        }

        foreach (['business_phone' => 'mobile', 'business_email' => 'email'] as $own => $signIn) {
            if (isset($input[$own], $input[$signIn]) && $input[$own] === $input[$signIn]) {
                $input[$own] = null;
            }
        }

        return $input;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(?Supplier $ignore = null, bool $complete = true): array
    {
        $required = $complete ? 'required' : 'nullable';
        $unique = fn (string $column) => $ignore === null
            ? Rule::unique(Supplier::class, $column)
            : Rule::unique(Supplier::class, $column)->ignore($ignore->id);

        return [
            // Personal.
            'contact_person_name' => [$required, 'string', 'max:255'],
            'email' => [$required, 'string', 'email', 'max:255', $unique('email')],
            'mobile' => [$required, 'string', 'max:20', self::E164, $unique('mobile')],
            'alternative_mobile' => ['nullable', 'string', 'max:20', self::E164, 'different:mobile'],
            'identity_document_type' => ['nullable', Rule::in(['national_id', 'passport']), 'required_with:identity_document_number'],
            'identity_document_number' => ['nullable', 'string', 'max:64', 'required_with:identity_document_type'],
            'personal_address' => ['nullable', 'string', 'max:1000'],

            // Business.
            'business_name' => [$required, 'string', 'max:255'],
            'business_type' => [$required, Rule::enum(SupplierBusinessType::class)],
            'business_registration_number' => ['nullable', 'string', 'max:255'],
            'trade_licence_number' => ['nullable', 'string', 'max:255'],
            'business_address' => [$required, 'string', 'max:1000'],
            'warehouse_address' => ['nullable', 'string', 'max:1000'],
            'business_phone' => ['nullable', 'string', 'max:20', self::E164],
            'business_email' => ['nullable', 'string', 'email', 'max:255'],
            'website_url' => ['nullable', 'string', 'url:http,https', 'max:500'],
            'tax_identification_number' => ['nullable', 'string', 'max:255'],
            'business_description' => ['nullable', 'string', 'max:2000'],
            'country_code' => [$required, 'string', 'size:2', Rule::in($this->countries->codes())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $phone = __('supplier.onboarding.errors.phone');

        return [
            'mobile.regex' => $phone,
            'alternative_mobile.regex' => $phone,
            'business_phone.regex' => $phone,
            'alternative_mobile.different' => __('supplier.onboarding.errors.same_mobile'),
            'mobile.unique' => __('supplier.onboarding.errors.mobile_taken'),
            'email.unique' => __('supplier.onboarding.errors.email_taken'),
        ];
    }

    /**
     * Only the profile columns, ready to write.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function columns(array $validated): array
    {
        return collect($validated)->only(self::FIELDS)->all();
    }
}
