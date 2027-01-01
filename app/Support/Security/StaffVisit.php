<?php

namespace App\Support\Security;

use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who is really at the keyboard while staff have a partner's or a vendor's
 * panel open (dashboard access): a change made then is recorded as theirs, and
 * never as the partner's or the vendor's own.
 */
final class StaffVisit
{
    /** Whoever makes a change in a partner's panel: the partner, or the visiting administrator. */
    public static function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user('web');

        return self::visitor($request, 'impersonation.admin_id') ?? $user;
    }

    /** The administrator visiting this vendor's panel, or null when it is the vendor. */
    public static function toVendor(Request $request, Supplier $supplier): ?User
    {
        return $request->session()->get('impersonation.supplier') === $supplier->public_id
            ? self::visitor($request, 'impersonation.supplier_by')
            : null;
    }

    private static function visitor(Request $request, string $key): ?User
    {
        $id = $request->hasSession() ? $request->session()->get($key) : null;

        return $id === null ? null : User::query()->whereKey((int) $id)->first();
    }
}
