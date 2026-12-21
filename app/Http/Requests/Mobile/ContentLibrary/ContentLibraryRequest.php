<?php

namespace App\Http\Requests\Mobile\ContentLibrary;

use Illuminate\Foundation\Http\FormRequest;

class ContentLibraryRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Matches the product's name or its BPC number. */
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
