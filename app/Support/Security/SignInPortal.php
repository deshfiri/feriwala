<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Which sign-in page a person on the `web` guard belongs to (D69): Partners at
 * `/login`, Banij's own staff at `/admin/login`.
 *
 * Both live in the `users` table, so one page used to let either in and sort
 * them out afterwards. Now a sign-in that can open the admin panel can only be
 * made on the admin page, and that page opens for nobody else. Vendors are a
 * separate guard with their own page already (D25).
 */
enum SignInPortal: string
{
    case Partner = 'partner';
    case Admin = 'admin';

    private const COOKIE = 'sign_in_portal';

    /**
     * The pages staff and Partners both use, by route name. A guest on any other
     * page outside the admin panel can only be a Partner.
     */
    private const SHARED_PAGES = [
        'logout', 'profile.*', 'security.*', 'user-password.*', 'appearance.*', 'two-factor.*', 'passkey.*',
        'password.confirm*', 'verification.*', 'notifications.*', 'cases.evidence.show',
    ];

    /**
     * The page a sign-in request was made on. Read from the route, never from
     * anything the browser sends: a field in the form could say anything.
     */
    public static function fromRequest(Request $request): self
    {
        return $request->routeIs('admin.*') ? self::Admin : self::Partner;
    }

    /**
     * Anybody holding a platform role or permission is staff here, even one
     * who also has a business: their session could open the admin panel.
     *
     * Read from the relations the permission checks load, so a page asks the
     * database once however many times it is asked whose it is.
     */
    public static function for(User $user): self
    {
        return $user->roles->isNotEmpty() || $user->permissions->isNotEmpty()
            ? self::Admin
            : self::Partner;
    }

    /**
     * Whoever is at the keyboard: staff looking at a Partner's dashboard are
     * signed in as the Partner, and are still staff.
     */
    public static function behind(User $user): self
    {
        return session()->has('impersonation.admin_id') ? self::Admin : self::for($user);
    }

    public static function forNotifiable(object $notifiable): self
    {
        return $notifiable instanceof User ? self::for($notifiable) : self::Partner;
    }

    /**
     * Where a guest is asked to sign in, by the page they opened.
     */
    public static function forGuest(Request $request): self
    {
        // Only staff have a visit to return from.
        if ($request->routeIs('admin.*', 'impersonation.stop') || self::isStaffAddress($request)) {
            return self::Admin;
        }

        // A confirmation link names whose address it is, and only they hold one.
        if ($request->routeIs('verification.verify') && $request->hasValidSignature()) {
            $owner = User::query()->whereKey($request->route('id'))->first();

            return $owner === null ? self::Partner : self::for($owner);
        }

        return $request->routeIs(...self::SHARED_PAGES) ? self::remembered($request) : self::Partner;
    }

    /**
     * The admin panel, and the API documentation two of its roles may read.
     */
    public static function isStaffAddress(Request $request): bool
    {
        return $request->is('admin', 'admin/*', 'docs/*');
    }

    public function admits(User $user): bool
    {
        return self::for($user) === $this;
    }

    public function loginRoute(): string
    {
        return $this === self::Admin ? 'admin.login' : 'login';
    }

    /**
     * Where a message about somebody's sign-in leads. The admin address opens
     * the same Security page, and asks staff to sign in on their own page first
     * on a phone they have never signed in on.
     */
    public function securityRoute(): string
    {
        return $this === self::Admin ? 'admin.security' : 'security.edit';
    }

    /**
     * Noted in the browser for the moments nobody is signed in to ask: somebody
     * who just signed out, and a session that ran out on a page staff and Partners
     * share. It only picks which page to show; who may sign in there is still
     * checked.
     */
    public function remember(): void
    {
        Cookie::queue(Cookie::forever(self::COOKIE, $this->value));
    }

    public static function isRemembered(Request $request): bool
    {
        return $request->hasCookie(self::COOKIE);
    }

    /** What this very request noted, as signing out does, before what the browser sent. */
    public static function remembered(Request $request): self
    {
        $page = Cookie::queued(self::COOKIE)?->getValue() ?? $request->cookie(self::COOKIE);

        return (is_string($page) ? self::tryFrom($page) : null) ?? self::Partner;
    }
}
