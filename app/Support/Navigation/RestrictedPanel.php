<?php

namespace App\Support\Navigation;

use App\Domain\Kyc\Queries\OutstandingKycRequest;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Support\Errors\ErrorKind;
use App\Support\Errors\RestrictedAccess;
use App\Support\Security\SignInPortal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * What a suspended (D147) or closed (D148) partner or vendor still sees of their
 * panel: the page saying so, which every other leads to, and the way to support.
 *
 * The one answer behind the route gates of both panels, the screen itself and
 * the shell that heads the menu with it, so none of them can disagree.
 *
 * Support tickets stay open, because that is the way back. So does the
 * verification Banij asked a suspended account for, while it is owed: a missed
 * deadline suspends an account by itself (§7.4), and sending it is how that is
 * put right. A closed account is asked for nothing.
 */
class RestrictedPanel
{
    /**
     * A staff login has its own profile and sign-in settings to keep, whatever
     * becomes of the business the same person owns (D23).
     *
     * @var list<string>
     */
    protected const STAFF_LOGIN_PREFIXES = ['profile.', 'security.', 'user-password.', 'appearance.'];

    public function __construct(
        protected OutstandingKycRequest $kycRequest,
    ) {}

    public function for(User|Supplier|null $holder): ?PanelRestriction
    {
        return PanelRestriction::of($holder);
    }

    /**
     * What the shell heads its menu with Account status for, if anything. Nothing for
     * Banij's own staff who also own the business: the admin panel is still theirs.
     */
    public function hidingMenuFor(User|Supplier|null $holder): ?PanelRestriction
    {
        return $holder instanceof User && $this->isStaff($holder) ? null : $this->for($holder);
    }

    public function opens(Request $request, User|Supplier $holder): bool
    {
        $name = (string) $request->route()?->getName();

        if ($holder instanceof Supplier) {
            return Str::startsWith($name, ['supplier.restricted', 'supplier.support.', 'supplier.logout'])
                || ($this->for($holder) === PanelRestriction::Suspended && (
                    // The password staff handed over is replaced before anything else.
                    $holder->must_change_password
                    || (Str::startsWith($name, 'supplier.kyc.') && $this->owesVerification($holder))
                ));
        }

        return Str::startsWith($name, 'support.')
            || (Str::startsWith($name, self::STAFF_LOGIN_PREFIXES) && $this->isStaff($holder))
            || (Str::startsWith($name, 'kyc.') && $this->owesVerification($holder));
    }

    /**
     * To the screen that says why. A request for data alone, from a page left
     * open since before, is told in words instead: it could not show a page.
     */
    public function turnAway(Request $request, User|Supplier $holder): RedirectResponse
    {
        if ($request->expectsJson() && ! $request->inertia()) {
            throw RestrictedAccess::because(ErrorKind::AccountInactive, (string) $this->for($holder)?->title());
        }

        // What the page before had to say ("your documents are with our team")
        // is still said, on the screen they end on.
        $request->session()->reflash();

        return redirect()->route($holder instanceof Supplier ? 'supplier.restricted' : 'account.restricted');
    }

    /**
     * Whether a person's mobile sign-in is shut with their business. Only
     * closing does that; staff keep theirs for the admin side.
     */
    public function shutsMobileFor(User|Supplier $holder): bool
    {
        return $this->for($holder) === PanelRestriction::Closed
            && ! ($holder instanceof User && $this->isStaff($holder));
    }

    /** Where to send the verification Banij is waiting for, or null when it is waiting for none. */
    public function verificationUrl(User|Supplier $holder): ?string
    {
        return $this->owesVerification($holder)
            ? route($holder instanceof Supplier ? 'supplier.kyc.create' : 'kyc.create', absolute: false)
            : null;
    }

    protected function isStaff(User $user): bool
    {
        return SignInPortal::for($user) === SignInPortal::Admin;
    }

    protected function owesVerification(User|Supplier $holder): bool
    {
        if ($this->for($holder) !== PanelRestriction::Suspended) {
            return false;
        }

        if ($holder instanceof Supplier) {
            $round = $holder->kycSubmissions()->first();

            // One staff rejected is still owed, and is given to the vendor again (D114).
            return $round !== null
                && $round->isReverification()
                && ($round->status->isEditable() || $round->status === SupplierKycStatus::Rejected);
        }

        return $holder->businessAccount !== null
            && $this->kycRequest->for($holder->businessAccount) !== null;
    }
}
