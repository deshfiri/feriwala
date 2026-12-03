<?php

namespace App\Http\Requests\Website;

use App\Domain\Website\Data\WebsiteCouponDetails;
use App\Domain\Website\Enums\WebsiteCouponScope;
use App\Domain\Website\Enums\WebsiteCouponType;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\WebsiteCouponList;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A partner's coupon form (D44). Whose website it is for is the controller's
 * question; this only holds the fields to their rules.
 */
class SaveWebsiteCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        $this->merge(['code' => is_string($code) ? mb_strtoupper(trim($code)) : $code]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $count = ['nullable', 'integer', 'min:1', 'max:1000000'];

        return [
            'code' => ['bail', 'required', 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9_-]+$/'],
            'description' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::enum(WebsiteCouponType::class)],
            'value' => ['required', new DecimalAmountRule],
            'min_order_amount' => ['nullable', new DecimalAmountRule],
            'max_discount_amount' => ['nullable', new DecimalAmountRule],
            'applies_to' => ['required', Rule::enum(WebsiteCouponScope::class)],
            'include_subcategories' => ['sometimes', 'boolean'],
            'eligible_quantity' => $count,
            'usage_limit' => $count,
            'usage_limit_per_customer' => $count,
            'is_active' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'products' => ['sometimes', 'array', 'max:500'],
            'products.*' => ['string', 'max:40'],
            'categories' => ['sometimes', 'array', 'max:500'],
            'categories.*' => ['string', 'max:40'],
            'brands' => ['sometimes', 'array', 'max:500'],
            'brands.*' => ['string', 'max:40'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => __('website.coupons.error.code'),
            'expires_at.after' => __('website.coupons.error.dates'),
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['type', 'value', 'applies_to'])) {
                return;
            }

            $value = DecimalAmount::parse((string) $this->input('value'));

            if (! $value->isPositive()) {
                $validator->errors()->add('value', __('website.coupons.error.value'));
            } elseif ($this->input('type') === WebsiteCouponType::Percent->value && $value->greaterThan(Money::fromDecimal('100'))) {
                $validator->errors()->add('value', __('website.coupons.error.percent'));
            }
        }];
    }

    /**
     * The form as a coupon for this website. What it is limited to must be
     * something the website sells, and at least one thing.
     *
     * @throws ValidationException
     */
    public function details(Website $website, WebsiteCouponList $list): WebsiteCouponDetails
    {
        /** @var array<string, mixed> $input */
        $input = $this->validated();
        $currency = Currency::tryFrom($website->currency_code) ?? Currency::base();
        $type = WebsiteCouponType::from((string) $input['type']);
        $scope = WebsiteCouponScope::from((string) $input['applies_to']);
        $value = DecimalAmount::parse((string) $input['value'], $currency);
        $time = fn (string $key): ?CarbonImmutable => empty($input[$key]) ? null : CarbonImmutable::parse((string) $input[$key]);
        $number = fn (string $key): ?int => empty($input[$key]) ? null : (int) $input[$key];

        $products = $scope === WebsiteCouponScope::Products
            ? $this->ids($list->productQuery($website)->whereIn('public_id', $this->picked('products'))->pluck('id'))
            : [];
        $brands = $scope === WebsiteCouponScope::Brands
            ? $this->ids($list->brandQuery($website)->whereIn('public_id', $this->picked('brands'))->pluck('id'))
            : [];
        $categories = $scope === WebsiteCouponScope::Categories
            ? $this->ids($list->categoryQuery($website)->whereIn('public_id', $this->picked('categories'))->pluck('id'))
            : [];

        if ($scope !== WebsiteCouponScope::All && [...$products, ...$brands, ...$categories] === []) {
            throw ValidationException::withMessages([$scope->value => __("website.coupons.error.{$scope->value}")]);
        }

        return new WebsiteCouponDetails(
            code: (string) $input['code'],
            description: trim((string) ($input['description'] ?? '')) ?: null,
            type: $type,
            currencyCode: $currency->value,
            amountOff: $type === WebsiteCouponType::Fixed ? $value : null,
            percentOff: $type === WebsiteCouponType::Percent ? $value->toDecimal() : null,
            minOrderAmount: $this->amount($input['min_order_amount'] ?? null, $currency),
            maxDiscountAmount: $this->amount($input['max_discount_amount'] ?? null, $currency),
            appliesTo: $scope,
            includeSubcategories: $this->boolean('include_subcategories', true),
            eligibleQuantity: $number('eligible_quantity'),
            usageLimit: $number('usage_limit'),
            usageLimitPerCustomer: $number('usage_limit_per_customer'),
            isActive: $this->boolean('is_active', true),
            startsAt: $time('starts_at'),
            expiresAt: $time('expires_at'),
            productIds: $products,
            categoryIds: $categories,
            brandIds: $brands,
        );
    }

    /**
     * @param  Collection<int, mixed>  $found
     * @return list<int>
     */
    protected function ids(Collection $found): array
    {
        return array_values($found->map(fn (mixed $id) => (int) $id)->all());
    }

    /**
     * @return list<string>
     */
    protected function picked(string $field): array
    {
        return array_values(array_map(strval(...), (array) $this->validated($field, [])));
    }

    /** Empty, or zero, is no limit. */
    protected function amount(mixed $value, Currency $currency): ?Money
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $amount = DecimalAmount::parse((string) $value, $currency);

        return $amount->isPositive() ? $amount : null;
    }
}
