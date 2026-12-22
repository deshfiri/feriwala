<?php

namespace App\Http\Requests\Mobile\Supplier\Kyc;

use Illuminate\Foundation\Http\FormRequest;

class SubmitKycRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            /** Required on a batch round: confirms what was given is the applicant's own and complete. Send `true`. */
            'confirm' => ['nullable', 'boolean'],
            /** One section to send on its own (D110): a group's `key` from the form, such as the Identity group. Left out, every section that is ready is sent, and the round once all are. */
            'section' => ['nullable', 'string', 'max:64'],
        ];
    }
}
