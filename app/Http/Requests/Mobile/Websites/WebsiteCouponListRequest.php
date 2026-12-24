<?php

namespace App\Http\Requests\Mobile\Websites;

use App\Domain\Website\Queries\WebsiteCouponList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebsiteCouponListRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Matches the coupon's code or description. */
            'search' => ['nullable', 'string', 'max:120'],
            /** Only coupons in this state: on, switched off, not started, ended, or used up. */
            'state' => ['nullable', 'string', Rule::in(WebsiteCouponList::STATES)],
        ];
    }
}
