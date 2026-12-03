<?php

namespace App\Domain\Website\Tracking;

/**
 * Customer details made fit to send to an advertising platform: normalised the
 * way Google, Meta and TikTok all ask, then SHA-256 hashed. Nothing leaves Banij
 * in the clear except what the platforms require unhashed (IP address, user
 * agent, their own cookie and click ids).
 *
 * The storefront hashes the same way before relaying a browser event, so the
 * same customer matches the same hash whichever side sent it.
 */
final class CustomerData
{
    public static function hash(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        if ($value === '') {
            return null;
        }

        // Already a SHA-256 hex digest (the storefront hashed it): kept as it is.
        if (preg_match('/^[a-f0-9]{64}$/', $value) === 1) {
            return $value;
        }

        return hash('sha256', $value);
    }

    public static function email(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /**
     * A phone number in E.164 digits without the plus, as the platforms want it:
     * a Bangladeshi 01XXXXXXXXX becomes 8801XXXXXXXXX.
     */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        if (preg_match('/^(?:880|0)?(1[3-9]\d{8})$/', $digits, $match) === 1) {
            return '880'.$match[1];
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    public static function name(?string $name): ?string
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/[^\p{L}\p{M}\s\-]/u', '', $name) ?? '';

        return $name === '' ? null : $name;
    }

    public static function city(?string $city): ?string
    {
        $city = mb_strtolower((string) $city);
        $city = preg_replace('/[^\p{L}\p{M}]/u', '', $city) ?? '';

        return $city === '' ? null : $city;
    }

    /**
     * The address as Google normalises it for user-provided data: Gmail and
     * Googlemail addresses lose the dots before the @.
     */
    public static function googleEmail(?string $email): ?string
    {
        $email = self::email($email);

        if ($email === null) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);

        return in_array($domain, ['gmail.com', 'googlemail.com'], true) ? str_replace('.', '', $local).'@'.$domain : $email;
    }

    /**
     * The hashed identifiers for one customer, keyed by what they are. `ph` is
     * Meta's form (digits with the country code); `ph_e164` is Google's and
     * TikTok's (E.164 with the leading +); `em_google` is Google's email form.
     *
     * @return array{em?: string, em_google?: string, ph?: string, ph_e164?: string, fn?: string, ln?: string, ct?: string, country?: string, external_id?: string}
     */
    public static function hashed(?string $email, ?string $phone, ?string $fullName = null, ?string $city = null, ?string $externalId = null): array
    {
        $parts = preg_split('/\s+/u', trim((string) $fullName)) ?: [];
        $first = $parts[0] ?? null;
        $last = count($parts) > 1 ? end($parts) : null;

        return array_filter([
            'em' => self::hash(self::email($email)),
            'em_google' => self::hash(self::googleEmail($email)),
            'ph' => self::hash(self::phone($phone)),
            'ph_e164' => self::hash(self::phone($phone) !== null ? '+'.self::phone($phone) : null),
            'fn' => self::hash(self::name($first)),
            'ln' => self::hash(self::name($last)),
            'ct' => self::hash(self::city($city)),
            'country' => ($email !== null || $phone !== null) ? self::hash('bd') : null,
            'external_id' => self::hash($externalId),
        ], static fn (?string $value) => $value !== null);
    }
}
