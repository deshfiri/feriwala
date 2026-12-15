<?php

namespace App\Support\Security;

use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;

/**
 * Somebody's passkeys as their Security page lists them, newest first: the same
 * list for Partners, staff and Vendors.
 */
class PasskeyList
{
    /**
     * @return array<int, array{id: int, name: string, authenticator: string|null, created_at_diff: string|null, last_used_at_diff: string|null}>
     */
    public static function for(PasskeyUser $user): array
    {
        return $user->passkeys()
            ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
            ->latest()
            ->get()
            ->map(fn (Passkey $passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => $passkey->created_at?->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->values()
            ->all();
    }
}
