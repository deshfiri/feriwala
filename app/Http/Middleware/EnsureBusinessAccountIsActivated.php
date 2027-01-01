<?php

namespace App\Http\Middleware;

use App\Domain\Account\MobileVerificationRequirement;
use App\Models\User;
use App\Support\Errors\ErrorKind;
use App\Support\Errors\RestrictedAccess;
use App\Support\Navigation\HomeRoute;
use App\Support\Navigation\RestrictedPanel;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps an unactivated business inside the onboarding funnel (§5.4, D23).
 *
 * Applied to the **business ERP only**. Administration is governed by identity
 * status plus a platform permission and never reaches this class, which is what
 * lets a Banij staff member work the KYC queue without owning a business
 * account, completing commercial KYC, or paying an activation fee.
 *
 * That is not a bypass. A suspended staff member still loses the admin panel —
 * {@see EnsureIdentityHasPlatformAccess} takes it, on the identity, before any
 * of this runs. What changed is *which* question closes the panel: being
 * barred from the platform, rather than not having bought a package.
 *
 * Applies to owner and invited staff alike. An invited member has no onboarding
 * of their own, so the account's status is the only thing that can answer for
 * them — and when the account is suspended, its members lose the ERP with it.
 * A suspended or closed account is not half-way through anything, so it does not
 * get the onboarding areas below either: {@see RestrictedPanel} says what is left
 * (D147, D148).
 *
 * An allow-list, not a block-list. A new ERP route is closed to an unactivated
 * account by default: forgetting to list a route locks it down, where
 * forgetting to add it to a block-list would quietly expose it.
 */
class EnsureBusinessAccountIsActivated
{
    /**
     * Route name prefixes reachable before the business is activated (§5.4).
     *
     * Every entry must match a real route — a prefix that matches nothing is
     * not harmless, it is a §5.4 area the user silently cannot reach. A test
     * asserts this, because the failure mode is invisible: `payment.` once sat
     * here matching nothing while the checkout routes were named `checkout.`.
     *
     * @var array<int, string>
     */
    public const ALLOWED_ROUTE_PREFIXES = [
        'onboarding.',      // activation status and the stepper
        'profile.',
        'kyc.',
        'packages.',        // selection and comparison
        'subscription.',    // what they chose, and what it will cost
        'checkout.',        // the combined activation payment and its return
        'security.',        // 2FA, passkeys, sessions
        'user-password.',
        'appearance.',      // light or dark: the person's own, like the two above
        'well-known.',      // passkey discovery, needed to sign in at all
        'staff.invitation.', // joining someone else's account needs no account
        'locale.',
        'notifications.',   // the header bell's read state
        'logout',
        'password.',

        /*
         * Confirming an email address (§5.1, P1-8). It has to open before
         * activation for the obvious reason: nobody gets activated without
         * confirming, and a gate that held this closed would be asking for a
         * step it also refuses to let anyone take.
         */
        'verification.',

        /*
         * The BD location lookups behind every address picker. Onboarding asks
         * for a residential and, optionally, a business address before the
         * account is approved (D39), so the picker must work then too.
         */
        'locations.',

        // Support tickets with Banij: a partner still onboarding needs help most.
        'support.',

        /*
         * Not the Learning Center: like the rest of the Partner panel it opens
         * on activation (D109, which closes what was opened on 2026-12-14).
         */

        ...self::PENDING_ROUTE_PREFIXES,
    ];

    /**
     * §5.4 areas that do not exist yet.
     *
     * Listed so they open the moment they are built rather than being
     * forgotten, and declared separately so the "no dead prefix" test can tell
     * a deliberate placeholder from a typo. Each entry is a standing reminder:
     * while it matches nothing, that §5.4 area is unreachable for everyone.
     *
     * @var array<int, string>
     */
    public const PENDING_ROUTE_PREFIXES = [];

    public function __construct(
        protected HomeRoute $home,
        protected RestrictedPanel $restricted,
        protected MobileVerificationRequirement $mobile,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->hasActivatedBusinessAccount()) {
            // A sign-in mobile Banij changed is verified first (D163); a changed
            // email is held by `verified`, before this is reached.
            return ! $this->isAllowed($request) && $this->mobile->holdsBack($user)
                ? redirect()->route('verification.show')
                : $next($request);
        }

        if ($this->restricted->for($user) !== null) {
            return $this->restricted->opens($request, $user)
                ? $next($request)
                : $this->restricted->turnAway($request, $user);
        }

        if ($this->isAllowed($request)) {
            return $next($request);
        }

        if ($user->businessAccount === null) {
            return $this->sendHome($request, $user);
        }

        // Redirected rather than refused with a 403: the account holder has
        // done nothing wrong, they have steps left. The stepper says which.
        return redirect()
            ->route('onboarding.status')
            ->with('info', __('Finish setting up your account to reach this.'));
    }

    /**
     * Somebody with no account at all is not half-way through onboarding. They
     * are an invitee waiting to join a business, or Banij's own staff -- and the
     * activation stepper 403s without an account, so sending them there turned
     * "you cannot see this page" into "you cannot use the product" (D23).
     *
     * Only the dashboard's address means "home", and leads there without a word.
     * Anybody else who asked for a page is told why they did not get it: staff
     * stay where they were, as being moved to their own dashboard read as a page
     * that had been ignored (2026-12-17).
     */
    protected function sendHome(Request $request, User $user): Response
    {
        if ($request->routeIs('dashboard')) {
            return redirect()->to($this->home->urlFor($user));
        }

        if (SignInPortal::for($user) === SignInPortal::Admin) {
            throw RestrictedAccess::because(ErrorKind::WrongAccount, __('errors.partner_page_as_staff'));
        }

        return redirect()
            ->to($this->home->urlFor($user))
            ->with('info', __('errors.partner_page_without_business'));
    }

    protected function isAllowed(Request $request): bool
    {
        return self::opensForAnybody($request->route()?->getName());
    }

    /**
     * Whether a page is for a trading business alone, so a sign-in does not end
     * on one that will not open for the person ({@see HomeRoute::afterSignIn()}).
     */
    public static function guards(?Route $route): bool
    {
        return $route !== null
            && array_intersect(['business.activated', self::class], $route->gatherMiddleware()) !== []
            && ! self::opensForAnybody($route->getName());
    }

    protected static function opensForAnybody(?string $name): bool
    {
        return $name !== null && Str::startsWith($name, self::ALLOWED_ROUTE_PREFIXES);
    }
}
