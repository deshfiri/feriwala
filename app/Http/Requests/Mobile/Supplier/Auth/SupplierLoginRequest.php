<?php

namespace App\Http\Requests\Mobile\Supplier\Auth;

use Illuminate\Foundation\Http\FormRequest;

class SupplierLoginRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            /** The email address or mobile number on the supplier account. */
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            /** A label for this phone, shown in the signed-in devices list. */
            'device_name' => ['required', 'string', 'max:100'],
        ];
    }
}
