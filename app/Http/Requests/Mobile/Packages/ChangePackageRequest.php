<?php

namespace App\Http\Requests\Mobile\Packages;

use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moving to another package (§8.3).
 */
class ChangePackageRequest extends FormRequest
{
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
            /** The `slug` of the package to move to, from `GET /subscription/change`. */
            'package' => ['required', 'string'],
            /** A gateway `name` from the options' `gateways`. @example sslcommerz */
            'gateway' => ['required', 'string', Rule::in(app(PaymentGatewayManager::class)->availableFor(Currency::base()))],
            /** A coupon code for an upgrade. The server checks it again; nothing sent here sets a price. */
            'coupon' => ['nullable', 'string', 'max:40'],
            /** True once the partner removed the coupon that applied itself. */
            'skip_automatic' => ['nullable', 'boolean'],
            /** The total the app was showing, as `quote.total.amount`. Sent, the payment is refused when it is now higher, and never charged from this. @example 25000.00 */
            'shown_total' => ['nullable', new DecimalAmountRule],
        ];
    }
}
