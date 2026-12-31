<?php

namespace App\Http\Requests\Package;

use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Data\PackageDiscount;
use App\Domain\Package\Data\PackageOfferInput;
use App\Domain\Package\Models\Package;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * A discount on one or more packages (D156), as its form sends it. What each box
 * holds is checked here; whether it fits each package is {@see ManagePackageOffer}'s.
 */
class SavePackageOfferRequest extends FormRequest
{
    /** When it starts, and how long it runs. */
    public const NOW = 'now';

    public const SCHEDULED = 'scheduled';

    public const OPEN = 'open';

    public const LIMITED = 'limited';

    /** What the date box sends, read in Banij's own timezone. */
    public const MOMENT = 'Y-m-d\TH:i';

    /** Who it can be for, each with a figure of its own. */
    public const FOR = ['registration', 'upgrade'];

    /** Authorisation is the controller's, through the policy, package by package. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'packages' => ['required', 'array', 'max:200'],
            'packages.*' => ['string', 'distinct'],

            ...$this->discountRules('registration'),
            ...$this->discountRules('upgrade'),

            'starts' => ['required', Rule::in([self::NOW, self::SCHEDULED])],
            'starts_at' => $this->input('starts') === self::SCHEDULED ? ['required', 'date_format:'.self::MOMENT] : ['exclude'],
            'duration' => ['required', Rule::in([self::OPEN, self::LIMITED])],
            'ends_at' => $this->input('duration') === self::LIMITED ? ['required', 'date_format:'.self::MOMENT] : ['exclude'],

            // The offers the form was opened with, by package.
            'versions' => ['nullable', 'array'],
            'versions.*' => ['string', 'max:64'],
        ];
    }

    /**
     * Switched off, a figure is not read, whatever is left in its boxes.
     *
     * @return array<string, array<int, string|ValidationRule|object>>
     */
    protected function discountRules(string $for): array
    {
        $type = DiscountType::tryFrom((string) $this->string("{$for}.type"));

        return [
            "{$for}.on" => ['required', 'boolean'],
            "{$for}.type" => $this->boolean("{$for}.on") ? ['required', Rule::enum(DiscountType::class)] : ['exclude'],
            "{$for}.value" => match (true) {
                ! $this->boolean("{$for}.on") || $type === null => ['exclude'],
                $type === DiscountType::Percentage => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'lt:100'],
                default => ['required', new DecimalAmountRule, 'numeric', 'gt:0'],
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [
            'packages.required' => (string) __('package.offer.errors.packages_required'),
            'starts_at.*' => (string) __('package.offer.errors.start_required'),
            'ends_at.*' => (string) __('package.offer.errors.end_required'),
        ];

        foreach (self::FOR as $for) {
            $messages["{$for}.value.*"] = (string) __($this->input("{$for}.type") === DiscountType::Fixed->value
                ? 'package.offer.errors.amount_required'
                : 'package.offer.errors.percent_required');
        }

        return $messages;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (! $this->boolean('registration.on') && ! $this->boolean('upgrade.on')) {
                $validator->errors()->add('registration.on', (string) __('package.offer.errors.for_required'));
            }
        });
    }

    /**
     * The packages it is for. An archived one is sold to nobody.
     *
     * @return Collection<int, Package>
     *
     * @throws ValidationException
     */
    public function packages(): Collection
    {
        /** @var list<string> $slugs */
        $slugs = $this->validated('packages');
        $packages = Package::query()->whereIn('slug', $slugs)->get();

        if ($packages->count() !== count($slugs)) {
            throw ValidationException::withMessages(['packages' => __('package.offer.errors.packages_required')]);
        }

        return $packages;
    }

    public function offer(): PackageOfferInput
    {
        return new PackageOfferInput(
            registration: $this->discount('registration'),
            upgrade: $this->discount('upgrade'),
            startsAt: $this->moment('starts_at'),
            endsAt: $this->moment('ends_at'),
        );
    }

    /**
     * @return array<string, string>
     */
    public function versions(): array
    {
        /** @var array<string, string> $versions */
        $versions = $this->validated('versions') ?? [];

        return $versions;
    }

    protected function discount(string $for): ?PackageDiscount
    {
        return self::read($this->validated("{$for}.type"), $this->validated("{$for}.value"));
    }

    /** A figure and its kind, as typed; null when there is none. */
    public static function read(?string $type, mixed $value): ?PackageDiscount
    {
        $typed = $type === null ? null : DecimalAmount::parseOrNull($value);

        return $type === DiscountType::Percentage->value
            ? PackageDiscount::of($typed?->toDecimal(), null)
            : PackageDiscount::of(null, $typed);
    }

    /** What a date box holds, as a moment in Banij's own timezone. */
    protected function moment(string $box): ?CarbonImmutable
    {
        $typed = $this->validated($box);

        return $typed === null
            ? null
            : CarbonImmutable::createFromFormat('!'.self::MOMENT, $typed, (string) config('app.timezone'));
    }
}
