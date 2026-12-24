<?php

namespace App\Http\Requests\Mobile\Websites;

use App\Http\Requests\Website\SaveWebsiteCouponRequest as WebSaveWebsiteCouponRequest;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A partner's coupon, sent from the app (D44).
 *
 * The rules are the web form's own, so the two cannot disagree; they are named
 * here only to describe them. What differs is time: a phone sends an offset
 * (usually UTC) where the web form sends the hour as typed.
 */
class SaveWebsiteCouponRequest extends WebSaveWebsiteCouponRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach (['starts_at', 'expires_at'] as $field) {
            $this->merge([$field => $this->inAppTimezone($this->input($field))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        return [
            ...$rules,
            /**
             * Capital letters, digits, `-` and `_`; small letters are made capital. Once per website.
             *
             * @example "EID10"
             */
            'code' => $rules['code'],
            /** A note for the partner. Customers do not see it. */
            'description' => $rules['description'],
            /** `fixed` takes an amount off, `percent` a percentage. */
            'type' => $rules['type'],
            /**
             * Decimal string. Flat Taka when `type` is `fixed`; the percentage, up to 100, when `percent`.
             *
             * @example "10"
             */
            'value' => $rules['value'],
            /** Smallest order the coupon works on, in flat Taka. Empty for no minimum. */
            'min_order_amount' => $rules['min_order_amount'],
            /** Most a `percent` coupon may take off, in flat Taka. Ignored when `type` is `fixed`. */
            'max_discount_amount' => $rules['max_discount_amount'],
            /** Anything but `all` needs at least one entry in the list of the same name. */
            'applies_to' => $rules['applies_to'],
            /** For `categories`: also cover the categories under them. Defaults to true. */
            'include_subcategories' => $rules['include_subcategories'],
            /** Most pieces the discount covers. Ignored when `applies_to` is `all`. */
            'eligible_quantity' => $rules['eligible_quantity'],
            /** Total uses allowed. Empty for no limit. */
            'usage_limit' => $rules['usage_limit'],
            /** Uses allowed per customer. Empty for no limit. */
            'usage_limit_per_customer' => $rules['usage_limit_per_customer'],
            /** Whether the coupon is switched on. Defaults to true. */
            'is_active' => $rules['is_active'],
            /** ISO 8601, kept to the minute. Dhaka time when sent without an offset. */
            'starts_at' => $rules['starts_at'],
            /** ISO 8601, kept to the minute. Dhaka time when sent without an offset. Must be after `starts_at`. */
            'expires_at' => $rules['expires_at'],
            /** `product.id` values from `GET /websites/{website}/products`. */
            'products' => $rules['products'],
            /** `id` values from `GET /websites/{website}/categories`. A category above those is in `options.categories` of `GET /catalog/partner-selling`. */
            'categories' => $rules['categories'],
            /** `options.brands` values from `GET /catalog/partner-selling`. Only brands this website sells. */
            'brands' => $rules['brands'],
        ];
    }

    /**
     * The same moment on the application's clock, to the minute. Anything that
     * is not a time is left as sent, for the `date` rule to refuse.
     */
    protected function inAppTimezone(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        $timezone = (string) config('app.timezone');

        try {
            return CarbonImmutable::parse($value, $timezone)->setTimezone($timezone)->format('Y-m-d\TH:i');
        } catch (InvalidFormatException) {
            return $value;
        }
    }
}
