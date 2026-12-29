<?php

namespace App\Domain\Account;

use App\Domain\Restriction\Exceptions\FeatureRestricted;
use Carbon\CarbonImmutable;

/**
 * When a suspension ends by itself (D149), said in the reader's language by the
 * bell, the vendor's list, the app and the email alike.
 */
final class SuspensionNotice
{
    /**
     * @param  array<string, mixed>  $data  a stored notification's data
     */
    public static function opensAt(array $data): ?string
    {
        $until = $data['suspended_until'] ?? null;
        $line = __('account.suspension.opens_at');

        return is_string($until) && is_string($line)
            ? str_replace(':date', FeatureRestricted::when(CarbonImmutable::parse($until)), $line)
            : null;
    }
}
