<?php

namespace App\Http\Requests\Order;

use App\Domain\Order\PartnerPaymentWindows;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Support\Localization\MobileNumber;
use App\Support\Money\Rules\DecimalAmountRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A Partner taking an order for their own customer. Shape only: the website is
 * found inside the Partner's own account, the delivery place is checked against
 * the location directory, and every price is the ERP's.
 */
class PlaceStoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'storefront' => ['required', 'string', 'max:40'],
            'token' => ['required', 'uuid'],
            'customer_name' => ['required', 'string', 'max:160'],
            // Only a Bangladeshi mobile (D141).
            'customer_phone' => ['bail', 'required', 'string', 'max:32', function (string $attribute, string $value, Closure $fail): void {
                if (! str_starts_with((string) app(MobileNumber::class)->normalise($value), '+880')) {
                    $fail(__('onboarding.mobile.invalid', ['country' => 'Bangladesh', 'example' => '1712-345678']));
                }
            }],
            'customer_email' => ['nullable', 'email', 'max:254'],
            // The area of the address list (D46), or the older four.
            'area_id' => ['nullable', 'string', 'max:80'],
            'division_id' => ['exclude_unless:area_id,null', 'required', 'integer'],
            'district_id' => ['exclude_unless:area_id,null', 'required', 'integer'],
            'upazila_id' => ['exclude_unless:area_id,null', 'required', 'integer'],
            'union_id' => ['exclude_unless:area_id,null', 'nullable', 'integer'],
            'line1' => ['required', 'string', 'max:255'],
            'postcode' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', new DecimalAmountRule],
            // The total the Partner was shown. Only compared with the ERP's own
            // figure, never used to price: a difference asks them to look again.
            'expected_total' => ['nullable', new DecimalAmountRule],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sku' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            // How the customer pays (D68): on delivery, as before, or online
            // from a link, within a time the Partner picks from the offered ones.
            // One of the storefront's own coupons, instead of a hand discount.
            'coupon_code' => ['nullable', 'string', 'max:64'],
            'payment_method' => ['nullable', Rule::in(WebsiteCheckoutRules::METHODS)],
            'payment_window_minutes' => ['exclude_unless:payment_method,online', 'required', 'integer', Rule::in(PartnerPaymentWindows::choices())],
            'send_sms' => ['exclude_unless:payment_method,online', 'boolean'],
            'send_email' => ['exclude_unless:payment_method,online', 'boolean'],
        ];
    }
}
