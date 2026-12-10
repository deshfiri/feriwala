<?php

namespace App\Support\Localization;

use Illuminate\Http\Request;

/**
 * Reads phone fields sent by the shared phone field (a country, then the
 * number) into E.164 before validation, through the one phone service every
 * Banij form uses ({@see InternationalMobile}).
 *
 * A number that cannot be resolved is left as typed, so the form's own rule
 * refuses it with a message instead of storing a guess.
 */
final class PhoneInput
{
    /**
     * @param  array<string, string>  $fields  phone field => the field naming its country
     */
    public static function normalise(Request $request, array $fields, string $fallback = 'BD'): void
    {
        $mobiles = app(InternationalMobile::class);
        $merge = [];

        foreach ($fields as $field => $countryField) {
            $value = data_get($request->all(), $field);

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $country = data_get($request->all(), $countryField);
            $resolved = $mobiles->read($value, is_string($country) && $country !== '' ? $country : null, $fallback);

            if ($resolved !== null) {
                data_set($merge, $field, $resolved);
            }
        }

        if ($merge !== []) {
            $request->merge(array_replace_recursive($request->all(), $merge));
        }
    }
}
