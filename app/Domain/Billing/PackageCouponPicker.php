<?php

namespace App\Domain\Billing;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use Illuminate\Contracts\Session\Session;

/**
 * Which coupon a package checkout is showing (D118, D124), one checkout at a
 * time: onboarding, an upgrade, a renewal.
 *
 * - A code the partner typed is kept in the session and checked again on every
 *   render and at payment, so nothing the browser holds decides the price.
 * - With no code typed, the best automatic coupon is shown, unless the partner
 *   removed it: Remove means no coupon, until they type one.
 */
class PackageCouponPicker
{
    public function __construct(
        protected CouponValidator $coupons,
        protected CouponFinder $finder,
    ) {}

    /** Keep a typed code for this checkout, or clear it: clearing also turns automatic coupons off. */
    public function apply(Session $session, string $checkout, ?string $code): void
    {
        $code = trim((string) $code);

        if ($code === '') {
            $session->forget($this->codeKey($checkout));
            $session->put($this->offKey($checkout), true);

            return;
        }

        $session->put($this->codeKey($checkout), $code);
        $session->forget($this->offKey($checkout));
    }

    /** The coupon this checkout shows: typed, automatic, or none. */
    public function outcome(Session $session, string $checkout, BusinessAccount $account, PackagePurchase $purchase): ?CouponOutcome
    {
        $code = $session->get($this->codeKey($checkout));

        if (is_string($code) && trim($code) !== '') {
            return $this->coupons->validateForPackage($code, $account, $purchase);
        }

        if ($session->get($this->offKey($checkout)) === true) {
            return null;
        }

        return $this->finder->bestForPackage($account, $purchase);
    }

    /**
     * The same choice for a caller that keeps no session, the app: the code it
     * sent, or with none the best automatic coupon unless it was removed.
     */
    public function forCode(mixed $code, bool $skipAutomatic, BusinessAccount $account, PackagePurchase $purchase): ?CouponOutcome
    {
        if (is_string($code) && trim($code) !== '') {
            return $this->coupons->validateForPackage(trim($code), $account, $purchase);
        }

        return $skipAutomatic ? null : $this->finder->bestForPackage($account, $purchase);
    }

    /** Forget this checkout's coupon, after it was refused at payment. */
    public function forget(Session $session, string $checkout): void
    {
        $session->forget($this->codeKey($checkout));
    }

    public function codeKey(string $checkout): string
    {
        return $checkout === 'activation' ? 'checkout.coupon' : "checkout.coupon.{$checkout}";
    }

    protected function offKey(string $checkout): string
    {
        return "checkout.coupon_off.{$checkout}";
    }
}
