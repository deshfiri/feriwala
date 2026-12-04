<?php

namespace App\Support\Localization;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;

/**
 * A mobile number from any country, chosen as a country plus the national
 * number (D39), and kept in E.164.
 *
 * The country picks the calling code (`config/dialling_codes.php`); the number
 * may be typed nationally (`01712 345678`), with its code (`8801712345678`) or
 * in full (`+8801712345678`). It must be a mobile number of that country
 * ({@see PhoneRules}). What cannot be resolved is refused rather than guessed.
 */
class InternationalMobile
{
    public function __construct(
        protected Repository $config,
        protected PhoneRules $rules,
    ) {}

    /**
     * @return array<string, array{0: string, 1: string}> ISO code => [calling code, name]
     */
    public function codes(): array
    {
        /** @var array<string, array{0: string, 1: string}> $codes */
        $codes = $this->config->get('dialling_codes', []);

        return $codes;
    }

    public function knows(?string $country): bool
    {
        return $country !== null && array_key_exists(strtoupper($country), $this->codes());
    }

    /**
     * Picker options, Bangladesh first and the rest by name.
     *
     * @return array<int, array{value: string, label: string, name: string, code: string}>
     */
    public function options(): array
    {
        $codes = $this->codes();
        $first = $codes['BD'] ?? null;
        unset($codes['BD']);
        uasort($codes, fn (array $a, array $b) => strcmp(Str::ascii($a[1]), Str::ascii($b[1])));

        $ordered = $first === null ? $codes : ['BD' => $first] + $codes;

        return array_map(
            fn (string $iso, array $entry) => ['value' => $iso, 'label' => $entry[1].' (+'.$entry[0].')', 'name' => $entry[1], 'code' => $entry[0]],
            array_keys($ordered),
            array_values($ordered),
        );
    }

    /**
     * The E.164 number, or null when it cannot be resolved for that country.
     */
    public function normalise(string $country, string $number): ?string
    {
        return $this->knows($country) ? $this->rules->resolve($country, $number) : null;
    }

    /**
     * The E.164 number from a form that may not say which country it is of: a
     * number written in full says so itself, any other is the fallback's.
     */
    public function read(string $number, ?string $country, string $fallback): ?string
    {
        $country ??= $this->split((string) preg_replace('/[^+0-9]/', '', $number), $fallback)['country'] ?? $fallback;

        return $this->normalise($country, $number);
    }

    /**
     * The country a stored E.164 number most likely belongs to, for filling a
     * picker back in: the longest calling code that prefixes it, then whoever of
     * those sharing the code has such a number, the given country first.
     *
     * @return array{country: string, national: string}|null
     */
    public function split(?string $e164, string $preferred = 'BD'): ?array
    {
        if ($e164 === null || ! str_starts_with($e164, '+')) {
            return null;
        }

        $best = null;

        foreach ($this->codes() as $iso => [$code]) {
            if (! str_starts_with($e164, '+'.$code)) {
                continue;
            }

            $longer = $best === null || strlen($code) > strlen($best[1]);
            $sameButPreferred = $best !== null && strlen($code) === strlen($best[1]) && $iso === strtoupper($preferred);

            if ($longer || $sameButPreferred) {
                $best = [$iso, $code];
            }
        }

        if ($best === null) {
            return null;
        }

        $national = substr($e164, strlen($best[1]) + 1);

        return ['country' => $this->rules->owner($best[0], $national) ?? $best[0], 'national' => $national];
    }
}
