<?php

namespace App\Domain\Supplier;

use App\Domain\Supplier\Models\Supplier;
use App\Support\Localization\InternationalMobile;
use App\Support\Security\LoginThrottle;

/**
 * Finds the Supplier a sign-in names, on the web and in the app alike: by the
 * email address, or by the mobile number however it was typed (national,
 * with its code, or in full).
 */
class SupplierLogin
{
    public function __construct(protected InternationalMobile $mobiles) {}

    public function find(string $login): ?Supplier
    {
        $login = trim($login);

        if (str_contains($login, '@')) {
            return Supplier::query()->where('email', LoginThrottle::normalize($login))->first();
        }

        $mobile = $this->mobiles->read($login, null, 'BD');

        return $mobile === null ? null : Supplier::query()->where('mobile', $mobile)->first();
    }
}
