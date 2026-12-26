<?php

namespace App\Http\Requests\Package;

use App\Domain\Package\Actions\ManagePackages;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\PackageFeatureType;
use App\Domain\Package\Models\Package;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SavePackageRequest extends FormRequest
{
    /** Charges §8.1 and §16.2 allow a package to carry. */
    public const CHARGE_TYPES = ['website_setup', 'website_maintenance', 'domain', 'hosting'];

    /** How often a charge recurs. */
    public const FREQUENCIES = ['once', 'monthly', 'quarterly', 'yearly'];

    /** The most lines a card may carry (D136). */
    public const MAX_CARD_LINES = 12;

    /**
     * Authorisation is the controller's, through the policy — one lookup, one
     * place.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $package = $this->route('package');

        return [
            'name' => ['required', 'string', 'max:120'],

            // The public identifier (§34.2). Unique because a duplicate would
            // make two packages indistinguishable in a URL and in every KYC
            // scope rule that names one.
            'slug' => [
                'required', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/',
                Rule::unique(Package::class, 'slug')
                    ->ignore($package instanceof Package ? $package->id : null),
            ],

            'short_description' => ['nullable', 'string', 'max:255'],
            'short_description_bn' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],

            // What the card says (D136): a badge, its own lines in English
            // and Bangla, and the package it says it includes.
            'badge' => ['nullable', 'string', 'max:40'],
            'badge_bn' => ['nullable', 'string', 'max:40'],
            'card_lines' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_CARD_LINES],
            'card_lines.*.en' => ['required', 'string', 'max:160'],
            'card_lines.*.bn' => ['nullable', 'string', 'max:160'],
            'builds_on' => [
                'nullable', 'string',
                Rule::exists(Package::class, 'slug')->whereNull('deleted_at'),
                Rule::notIn([$package instanceof Package ? $package->slug : '']),
            ],

            // Entered in Taka by the administrator; parsed into exact Money in
            // packageAttributes() below, at this HTTP boundary (D26, §36.1).
            'fee' => ['required', new DecimalAmountRule],
            'registration_fee' => ['nullable', new DecimalAmountRule],
            'renewal_fee' => ['nullable', new DecimalAmountRule],
            // The least the package may be sold for (D124): no coupon goes below
            // it, and none works on the package until it is set.
            'minimum_price' => ['nullable', new DecimalAmountRule],
            'required_deposit' => ['nullable', new DecimalAmountRule],
            'minimum_balance' => ['nullable', new DecimalAmountRule],
            'currency_code' => ['required', 'string', 'size:3'],

            'validity_days' => ['nullable', 'integer', 'min:1'],
            'renewal_frequency' => ['nullable', Rule::in(self::FREQUENCIES)],
            'grace_period_days' => ['nullable', 'integer', 'min:0'],

            'available_from' => ['nullable', 'date'],
            'available_until' => ['nullable', 'date', 'after:available_from'],

            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],

            // Entitlements, keyed by the enum so a typo cannot invent one.
            'features' => ['sometimes', 'array'],
            'features.*' => ['nullable'],

            'charges' => ['sometimes', 'array'],
            'charges.*.charge_type' => ['required_with:charges.*.amount', Rule::in(self::CHARGE_TYPES)],
            'charges.*.amount' => ['required_with:charges.*.charge_type', new DecimalAmountRule],
            'charges.*.frequency' => ['nullable', Rule::in(self::FREQUENCIES)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $data = $validator->getData();

            foreach ($data['features'] ?? [] as $key => $value) {
                $feature = PackageFeature::tryFrom((string) $key);

                if ($feature === null) {
                    // A feature nobody can read is one that silently grants
                    // nothing, which is worse than a rejected form.
                    $validator->errors()->add(
                        "features.{$key}",
                        __('“:key” is not a package feature.', ['key' => $key]),
                    );

                    continue;
                }

                // A limit is a whole number, none at all (0), or unlimited,
                // said in so many words (D136): a blank box is not unlimited.
                if ($feature->type() === PackageFeatureType::Limit
                    && ! in_array($value, [null, '', ManagePackages::UNLIMITED], true)
                    && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                    $validator->errors()->add(
                        "features.{$key}",
                        __('package.form.limit_invalid'),
                    );
                }

                if ($value === ManagePackages::UNLIMITED && $feature->type() === PackageFeatureType::Limit && ! $feature->allowsUnlimited()) {
                    $validator->errors()->add(
                        "features.{$key}",
                        __('package.form.limit_needs_figure'),
                    );
                }
            }

            /*
             * A package that includes a dedicated website but allows none
             * shows the partner a website they can never set up. Blank stores
             * nothing, which reads as the default of none.
             */
            $features = is_array($data['features'] ?? null) ? $data['features'] : [];
            $includesWebsite = filter_var(
                $features[PackageFeature::DedicatedWebsite->value] ?? false,
                FILTER_VALIDATE_BOOL,
            );
            $websiteLimit = $features[PackageFeature::WebsiteLimit->value] ?? null;

            if ($includesWebsite && (blank($websiteLimit) || (int) $websiteLimit < 1)) {
                $validator->errors()->add(
                    'features.'.PackageFeature::WebsiteLimit->value,
                    __('A package that includes a dedicated website must allow at least one website.'),
                );
            }

            /*
             * A renewal fee with no frequency renews on no schedule, and a
             * frequency with no fee renews for free. Either is a package that
             * behaves differently from how it reads. Skipped when the amount
             * itself already failed DecimalAmountRule above — nothing to check
             * a malformed string against.
             */
            $frequency = $data['renewal_frequency'] ?? null;
            $renewalFee = $validator->errors()->has('renewal_fee')
                ? null
                : DecimalAmount::parseOrNull($data['renewal_fee'] ?? null);

            if ($renewalFee !== null && $renewalFee->isPositive() && blank($frequency)) {
                $validator->errors()->add(
                    'renewal_frequency',
                    __('A renewal fee needs a renewal frequency.'),
                );
            }
        });
    }

    /**
     * The package's own columns.
     *
     * Not called `attributes()`: FormRequest already defines that for
     * validation display names, and overriding it would break every error
     * message this form produces.
     *
     * The Taka strings the administrator typed are converted to {@see Money}
     * here, at the HTTP boundary — {@see ManagePackages} receives exactly
     * what the columns expect: a {@see Money} instance MoneyCast accepts
     * directly (D26).
     *
     * @return array<string, mixed>
     */
    public function packageAttributes(): array
    {
        $currency = Currency::tryFrom((string) $this->string('currency_code')) ?? Currency::base();
        $attributes = $this->safe()->except(['features', 'charges', 'fee', 'registration_fee', 'renewal_fee', 'minimum_price', 'required_deposit', 'minimum_balance', 'card_lines', 'builds_on']);
        $validated = $this->validated();

        // Left alone when the form does not send them, so an older form or
        // client saving a package never wipes what its card says.
        if (array_key_exists('card_lines', $validated)) {
            $attributes['card_lines'] = $this->cardLines();
        }

        if (array_key_exists('builds_on', $validated)) {
            $attributes['builds_on_package_id'] = filled($validated['builds_on'])
                ? Package::query()->where('slug', $validated['builds_on'])->value('id')
                : null;
        }

        // No grace is zero days: the column holds a number, never nothing.
        if (array_key_exists('grace_period_days', $attributes) && $attributes['grace_period_days'] === null) {
            $attributes['grace_period_days'] = 0;
        }

        return [
            ...$attributes,
            'fee' => DecimalAmount::parse($this->validated('fee'), $currency),
            'registration_fee' => DecimalAmount::parseOrNull($this->validated('registration_fee'), $currency),
            'renewal_fee' => DecimalAmount::parseOrNull($this->validated('renewal_fee'), $currency),
            'minimum_price' => DecimalAmount::parseOrNull($this->validated('minimum_price'), $currency),
            'required_deposit' => DecimalAmount::parseOrNull($this->validated('required_deposit'), $currency),
            'minimum_balance' => DecimalAmount::parseOrNull($this->validated('minimum_balance'), $currency),
        ];
    }

    /**
     * The card's lines, trimmed, in the order written; null when there are
     * none, so the card falls back to lines from the package's settings.
     *
     * @return array<int, array{en: string, bn: string|null}>|null
     */
    protected function cardLines(): ?array
    {
        /** @var array<int, array{en?: mixed, bn?: mixed}> $lines */
        $lines = $this->validated('card_lines') ?? [];

        $clean = [];

        foreach ($lines as $line) {
            $english = trim((string) ($line['en'] ?? ''));

            if ($english === '') {
                continue;
            }

            $bangla = trim((string) ($line['bn'] ?? ''));
            $clean[] = ['en' => $english, 'bn' => $bangla === '' ? null : $bangla];
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public function featureValues(): array
    {
        /** @var array<string, mixed> $features */
        $features = $this->validated('features') ?? [];

        return $features;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function chargeRows(): array
    {
        /** @var array<int, array<string, mixed>> $charges */
        $charges = $this->validated('charges') ?? [];
        $currency = Currency::tryFrom((string) $this->string('currency_code')) ?? Currency::base();

        return array_map(function (array $charge) use ($currency) {
            $amount = DecimalAmount::parseOrNull($charge['amount'] ?? null, $currency);

            return [
                ...$charge,
                'amount' => $amount ?? Money::zero($currency),
            ];
        }, $charges);
    }
}
