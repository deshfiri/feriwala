<?php

namespace App\Support\Localization;

/**
 * What a mobile number looks like in each country, from
 * `resources/data/phone-rules.json`. The phone field in the browser reads the
 * same file (`resources/js/lib/phone.ts`), so what the page accepts the server
 * accepts, and the other way round.
 */
class PhoneRules
{
    /** @var array<string, array{name: string, code: string, mobile: string, lengths: array<int, int>, example: string, main?: bool, prefix?: string, rewrite?: string}>|null */
    protected ?array $countries = null;

    /**
     * The E.164 number, or null when it is not a mobile of that country.
     *
     * A number of another country with the same calling code is taken too: a
     * Canadian number typed beside the American flag is the same `+1` number.
     */
    public function resolve(string $country, string $number): ?string
    {
        $country = strtoupper($country);
        $rule = $this->countries()[$country] ?? null;
        $digits = $this->plain($number);

        if ($rule === null || $digits === null) {
            return null;
        }

        $code = $rule['code'];

        if (str_starts_with($digits, '+')) {
            if (! str_starts_with($digits, '+'.$code)) {
                return null;
            }

            $typed = [substr($digits, strlen($code) + 1)];
        } else {
            $typed = [$digits];

            if (str_starts_with($digits, $code)) {
                $typed[] = substr($digits, strlen($code));
            }
        }

        foreach ($this->sharing($country) as $iso) {
            foreach ($typed as $candidate) {
                $national = $this->national($iso, $candidate);

                if ($national !== null) {
                    return '+'.$code.$national;
                }
            }
        }

        return null;
    }

    /**
     * The country whose mobile this national number is, among those sharing a
     * calling code with the given one, which is asked first.
     */
    public function owner(string $country, string $national): ?string
    {
        foreach ($this->sharing($country) as $iso) {
            if ($this->matches($iso, $national)) {
                return $iso;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{name: string, code: string, mobile: string, lengths: array<int, int>, example: string, main?: bool, prefix?: string, rewrite?: string}>
     */
    public function countries(): array
    {
        return $this->countries ??= $this->read();
    }

    /**
     * @return array<string, array{name: string, code: string, mobile: string, lengths: array<int, int>, example: string, main?: bool, prefix?: string, rewrite?: string}>
     */
    protected function read(): array
    {
        return json_decode((string) file_get_contents(resource_path('data/phone-rules.json')), true, flags: JSON_THROW_ON_ERROR)['countries'];
    }

    /**
     * Digits with an optional leading plus, or null when anything else was typed.
     */
    protected function plain(string $number): ?string
    {
        // Bangla and Arabic digits are digits.
        $number = strtr(trim($number), array_combine(
            [...mb_str_split('০১২৩৪৫৬৭৮৯'), ...mb_str_split('٠١٢٣٤٥٦٧٨٩')],
            [...range('0', '9'), ...range('0', '9')],
        ));
        $digits = preg_replace('/[\s\-.()\/]/u', '', $number) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = '+'.substr($digits, 2);
        }

        return preg_match('/^\+?[0-9]{4,20}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * The country itself, then the others with its calling code, its main one first.
     *
     * @return array<int, string>
     */
    protected function sharing(string $country): array
    {
        $country = strtoupper($country);
        $code = $this->countries()[$country]['code'] ?? null;
        $others = array_filter(
            $this->countries(),
            fn (array $rule, string $iso) => $rule['code'] === $code && $iso !== $country,
            ARRAY_FILTER_USE_BOTH,
        );
        uasort($others, fn (array $a, array $b) => ($b['main'] ?? false) <=> ($a['main'] ?? false));

        return $code === null ? [] : [$country, ...array_keys($others)];
    }

    protected function matches(string $iso, string $national): bool
    {
        return preg_match('/^(?:'.$this->countries()[$iso]['mobile'].')$/D', $national) === 1;
    }

    /**
     * The number as dialled from abroad: as typed, or without the `0` (or
     * whatever that country writes) in front of it.
     */
    protected function national(string $iso, string $typed): ?string
    {
        if ($this->matches($iso, $typed)) {
            return $typed;
        }

        $rule = $this->countries()[$iso];

        if (! isset($rule['prefix']) || preg_match('/^(?:'.$rule['prefix'].')/', $typed, $found) !== 1) {
            return null;
        }

        $groups = preg_match_all('/\((?!\?)/', $rule['prefix']);
        $rest = substr($typed, strlen($found[0]));
        $kept = isset($rule['rewrite']) && ($found[$groups] ?? '') !== ''
            ? preg_replace_callback('/\$(\d)/', fn (array $slot) => $found[(int) $slot[1]] ?? '', $rule['rewrite']).$rest
            : $rest;

        return $this->matches($iso, $kept) ? $kept : null;
    }
}
