<?php

namespace App\Http\Middleware;

use App\Domain\Account\ContactVerification\ChangedContact;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Supplier\Models\Supplier;
use App\Support\Navigation\PanelRestriction;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Vendor whose sign-in email or mobile staff changed verifies the new one
 * before going on (D163), as a partner does. Only a changed one holds them: a
 * contact never verified since registering is the application's own step.
 *
 * A suspended or closed Vendor is left alone: {@see EnsurePanelIsOpen} decides
 * what opens for them, and the verification screen is not part of it.
 */
class EnsureSupplierContactsAreVerified
{
    /** Where a Vendor who has something to verify may still go. */
    protected const ALLOWED = [
        'supplier.verification.*',
        'supplier.security.*',
        'supplier.password.*',
        'supplier.passkey.*',
        'supplier.support.*',
        'supplier.notifications.*',
        'supplier.restricted',
        'supplier.logout',
    ];

    public function __construct(
        protected ChangedContact $changed,
        protected MobileVerificationRequirement $mobile,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $supplier = $request->user('supplier');

        if ($supplier instanceof Supplier
            && ! $request->routeIs(...self::ALLOWED)
            && PanelRestriction::of($supplier) === null
            && $this->holdsBack($supplier)) {
            return redirect()->route('supplier.verification.notice');
        }

        return $next($request);
    }

    protected function holdsBack(Supplier $supplier): bool
    {
        return $this->changed->awaitsProof($supplier, 'email')
            || ($this->mobile->isRequired() && $this->changed->awaitsProof($supplier, 'mobile'));
    }
}
