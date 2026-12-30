<?php

namespace App\Support\Navigation;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Account\Models\AccountInvitation;
use App\Http\Middleware\EnsureBusinessAccountIsActivated;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Where a signed-in person belongs (§5.4, D23).
 *
 * One place, because there are three: signing in, being turned away by the
 * §5.4 funnel gate, and finishing registration. Each was answering "/dashboard"
 * on its own, and for a Banij staff member that answer is wrong in a way
 * that locks them out entirely — the dashboard is business ERP, the gate sends
 * them to the onboarding stepper, and the stepper refuses somebody with no
 * business account. Three correct-looking steps produced a 403 at the front
 * door.
 *
 * D23 exists precisely so platform staff need no business account. This is what
 * makes that true at the moment they sign in.
 *
 * The order is deliberate: an account first (most people have one), then an
 * invitation waiting to be accepted, then the administrative screens in the
 * order a person holding several would most likely want them, then a screen
 * every identity can reach whatever else is true of them.
 */
class HomeRoute
{
    public function __construct(
        protected MobileVerificationRequirement $mobile,
    ) {}

    /**
     * The administrative screens whose permissions make someone platform staff.
     *
     * Each is a route name and the permission that opens it. Holding any one
     * of them sends the person to the admin dashboard.
     *
     * @return array<string, array{0: PermissionModule, 1: PermissionAction}>
     */
    protected static function adminLandings(): array
    {
        return [
            'admin.kyc.index' => [PermissionModule::Kyc, PermissionAction::View],
            'admin.activations.index' => [PermissionModule::Account, PermissionAction::View],
            'admin.packages.index' => [PermissionModule::Package, PermissionAction::View],
            'admin.kyc.batch-builder.index' => [PermissionModule::KycBatch, PermissionAction::View],
        ];
    }

    /**
     * The route name this person should land on.
     */
    public function nameFor(?User $user): string
    {
        if ($user === null) {
            return 'login';
        }

        /*
         * Before anything else. An unverified identity has not yet shown that
         * it reads the mailbox it registered with, and every destination below
         * this line sits behind the `verified` middleware — so answering with
         * one of them produces a redirect straight back here, which is the
         * loop this class exists to prevent (§5.1).
         *
         * It is an identity question, not a commercial one: platform staff and
         * business owners alike come through here, and neither reaches their
         * own landing until the address is confirmed.
         */
        if (! $user->hasVerifiedEmail()) {
            return 'verification.show';
        }

        // The other half of the same screen (D152): an owner setting up a
        // business carries on where they left off.
        if ($this->mobile->holdsBack($user)) {
            return 'verification.show';
        }

        if ($user->businessAccount !== null) {
            return 'dashboard';
        }

        if ($this->openInvitationFor($user) !== null) {
            return 'staff.invitation.show';
        }

        /*
         * Any administrative permission opens the staff overview. It is the
         * panel's front door — every card on it is gated on the permission of
         * the screen it links to — so staff land on the dashboard rather than
         * on whichever queue happens to rank first.
         */
        foreach (self::adminLandings() as [$module, $action]) {
            if ($user->can(PermissionCatalogue::name($module, $action))) {
                return 'admin.dashboard';
            }
        }

        /*
         * Somebody with no business, no invitation and no administrative
         * permission. Rare — a login whose roles have been withdrawn — but
         * "rare" is not "never", and the alternative is the 403 loop this class
         * exists to prevent. Profile is on the §5.4 allow-list, so it opens for
         * any identity.
         */
        return 'profile.edit';
    }

    /**
     * The URL, with whatever parameter that route needs.
     */
    public function urlFor(?User $user): string
    {
        $name = $this->nameFor($user);

        if ($name === 'staff.invitation.show' && $user !== null) {
            $invitation = $this->openInvitationFor($user);

            if ($invitation !== null) {
                return route($name, $invitation->token, absolute: false);
            }

            $name = 'profile.edit';
        }

        return route($name, absolute: false);
    }

    /**
     * Where somebody goes who has just signed in: back to the page that asked
     * them to, when it is one of theirs. Having tried another panel's address
     * first must not end a correct sign-in at that panel's refusal.
     */
    public function afterSignIn(Request $request): string
    {
        /** @var User $user */
        $user = $request->user('web');

        $intended = (string) $request->session()->pull('url.intended');
        $page = Request::create($intended);

        $isTheirs = match (true) {
            $intended === '', $page->is('vendor', 'vendor/*') => false,
            SignInPortal::isStaffAddress($page) => SignInPortal::for($user) === SignInPortal::Admin,
            $user->businessAccount === null => ! $this->isForABusiness($page),
            default => true,
        };

        if ($isTheirs) {
            return $intended;
        }

        // Staff who also own a business signed in on the admin page: it is the
        // only one that admits them, and the panel they asked for.
        return $this->nameFor($user) === 'dashboard' && SignInPortal::for($user) === SignInPortal::Admin
            ? route('admin.dashboard', absolute: false)
            : $this->urlFor($user);
    }

    /**
     * A Partner's page, which opens for nobody without a business: staff whose
     * browser last tried one would sign in to a refusal.
     */
    protected function isForABusiness(Request $page): bool
    {
        try {
            return EnsureBusinessAccountIsActivated::guards(Route::getRoutes()->match($page));
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    protected function openInvitationFor(User $user): ?AccountInvitation
    {
        return AccountInvitation::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])
            ->live()
            ->orderByDesc('id')
            ->first();
    }
}
