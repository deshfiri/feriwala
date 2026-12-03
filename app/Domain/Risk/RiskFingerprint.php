<?php

namespace App\Domain\Risk;

use App\Domain\Risk\Enums\RiskListKind;

/**
 * A number, an internet address or a device as a keyed hash (D47): the same one
 * always gives the same hash, and nobody reading the database can turn it back.
 */
class RiskFingerprint
{
    public function of(RiskListKind $kind, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = $kind === RiskListKind::Ip ? self::network($value) : $value;

        return $value === null ? null : hash_hmac('sha256', 'risk|'.$kind->value.'|'.$value, (string) config('app.key'));
    }

    /**
     * The address as it is compared: an IPv4 address whole, an IPv6 one by its
     * household (/64), because a device changes the rest every day.
     */
    public static function network(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 4) {
            return (string) inet_ntop($packed);
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** The address with its last part hidden, for a person to read. */
    public static function maskIp(?string $ip): ?string
    {
        $network = $ip === null ? null : self::network($ip);

        if ($network === null) {
            return null;
        }

        return str_contains($network, ':') ? $network : (string) preg_replace('/\.\d+$/', '.•••', $network);
    }

    /** A device is known by a short code made from its hash. */
    public static function deviceCode(?string $hash): ?string
    {
        return $hash === null ? null : strtoupper(substr($hash, 0, 8));
    }
}
