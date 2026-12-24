<?php

namespace App\Http\Middleware;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Data\AccountContext;
use App\Domain\Account\OnboardingProgress;
use App\Domain\Account\StaffAllowance;
use App\Domain\Notification\Events\NotificationsChanged;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Package\Entitlements;
use App\Domain\Risk\RiskSettings;
use App\Domain\Settings\Branding;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Erp\WebsiteShortcutController;
use App\Models\User;
use App\Support\Localization\InterfaceLines;
use App\Support\Localization\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\Support\SessionKey;

class HandleInertiaRequests extends Middleware
{
    /**
     * The pages of setting up an account, each opening with the stepper.
     *
     * @var list<string>
     */
    protected const ONBOARDING_PAGES = [
        'onboarding.status',
        'verification.mobile',
        'packages.index',
        'checkout.show',
        'kyc.create',
        'kyc.history',
        'onboarding.business.edit',
        'onboarding.review.show',
    ];

    public function __construct(
        protected StaffAllowance $allowance,
        protected RecentNotifications $notifications,
        protected Entitlements $entitlements,
        protected Branding $branding,
    ) {}

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Every ability the sidebar and command palette gate a link on.
     *
     * Declared as data so the list can be read back by a test and compared
     * against what `resources/js/hooks/use-navigation.ts` actually asks for.
     * Add a navigation entry, add its ability here.
     *
     * @var array<int, array{0: PermissionModule, 1: PermissionAction}>
     */
    public const NAVIGATION_ABILITIES = [
        [PermissionModule::Kyc, PermissionAction::View],

        // Partner support tickets: the queue, an agent's own signature (who may
        // reply), and the settings (departments, notifications, signatures).
        [PermissionModule::Support, PermissionAction::View],
        [PermissionModule::Support, PermissionAction::Create],
        [PermissionModule::Support, PermissionAction::ManageSettings],

        // KYC batch templates (D30): the nav entry needs view; the page then
        // says which of build / activate / assign / review the viewer holds.
        [PermissionModule::KycBatch, PermissionAction::View],
        [PermissionModule::KycBatch, PermissionAction::Create],
        [PermissionModule::KycBatch, PermissionAction::Activate],
        [PermissionModule::KycBatch, PermissionAction::Assign],
        [PermissionModule::KycBatch, PermissionAction::Review],
        [PermissionModule::KycBatch, PermissionAction::ViewSensitiveData],
        [PermissionModule::Account, PermissionAction::View],

        // The activity log (§36.2).
        [PermissionModule::Audit, PermissionAction::ViewAuditLogs],
        [PermissionModule::Audit, PermissionAction::ManageSettings],

        // Deciding requests to erase an account (§5.3).
        [PermissionModule::Account, PermissionAction::Delete],
        [PermissionModule::Supplier, PermissionAction::Delete],

        [PermissionModule::Package, PermissionAction::View],

        /*
         * The central catalogue (§11, §12). Its own permission rather than a
         * broader admin check: §12 makes catalogue authorship a platform
         * privilege, and a business account holds none of it — so this ability
         * is false for every partner and the link never appears.
         */
        [PermissionModule::Catalog, PermissionAction::View],

        // Central stock and the warehouses holding it (§19). Its own permission:
        // counting stock is not writing the catalogue, and a partner holds neither.
        [PermissionModule::Inventory, PermissionAction::View],

        // Every order, for the staff who review them (§18.4). A partner follows
        // their own orders on their own page and holds none of this.
        [PermissionModule::Order, PermissionAction::View],

        // Every partner storefront, for the staff who administer them (§16.3).
        // A partner runs their own on their own pages and holds none of this.
        [PermissionModule::Website, PermissionAction::View],

        // What every partner may charge for what they sell (§15.1). Its own
        // permission: setting the bounds for the platform is not the same job
        // as administering one storefront.
        [PermissionModule::Website, PermissionAction::ManageSettings],

        // The multi-level referral configuration (D24). Seeing it and changing
        // it are separate permissions; the screen is reached by seeing.
        [PermissionModule::Referral, PermissionAction::ViewSettings],

        // Platform-wide referral commissions and chains (D24). A partner sees
        // only their own, on their own page, and holds none of this.
        [PermissionModule::Referral, PermissionAction::View],

        // Billing rules, payment gateways and the payment log (§9, §26.4, §42).
        [PermissionModule::Payment, PermissionAction::View],

        // Deciding, sending or settling a refund, each of which is worked from
        // the returns desk (P6-12): these reach it without `order.view`.
        [PermissionModule::Payment, PermissionAction::Approve],
        [PermissionModule::Payment, PermissionAction::ReverseTransaction],

        // The Returns, Exchanges & Damages workspace (D35): its one nav entry shows
        // for whoever may see any of the three kinds of case, and each kind's
        // own permission says which of them is in its queue.
        [PermissionModule::ReturnCase, PermissionAction::View],
        [PermissionModule::Exchange, PermissionAction::View],
        [PermissionModule::Damage, PermissionAction::View],

        // Whether customers hear about their own payments is its own decision,
        // and its own permission (§30).
        [PermissionModule::Sms, PermissionAction::View],
        // Admin → Notifications: what Banij tells partners and vendors by email, SMS and the bell.
        [PermissionModule::Notification, PermissionAction::View],

        // Account wallets and their ledgers (§23, §33.7). Separate from
        // `payment.view`: reconciling what a gateway sent and reading what a
        // business holds are different jobs.
        [PermissionModule::Wallet, PermissionAction::View],

        // The platform's logo and browser icon.
        [PermissionModule::System, PermissionAction::ManageSettings],

        // The Supplier account domain's staff screens (D25). One per screen,
        // each its own permission — seeing pricing is never implied by
        // seeing the listing queue.
        [PermissionModule::Supplier, PermissionAction::View],
        [PermissionModule::SupplierListing, PermissionAction::View],
        [PermissionModule::SupplierPricing, PermissionAction::View],
        [PermissionModule::SupplierStock, PermissionAction::View],

        // Supplier payables and their settlement queue (D25, P13-22/P13-23).
        // Missing since the payables screen itself was added (888a6a9) — the
        // link was gated on this key from the start, but the key was never
        // added here, so it silently never appeared for anyone, Super Admin
        // included (§33's Gate::before grants the ability; it does not add a
        // missing entry to this list).
        [PermissionModule::SupplierPayable, PermissionAction::View],

        // Supplier withdrawals (D25, P13-24), reusing the existing
        // Client/Partner Withdrawal module rather than a Supplier-specific one.
        [PermissionModule::Withdrawal, PermissionAction::View],

        // The Roles & Permissions screens (commit-order item 6). Missing
        // since the "Roles & permissions" nav link itself was added — the
        // exact same failure mode as the SupplierPayable entry above: the
        // link was gated on this key from the start, but the key was never
        // added here, so it silently never appeared for anyone, Super Admin
        // included (Gate::before grants the ability; it does not add a
        // missing entry to this list).
        [PermissionModule::Access, PermissionAction::View],

        // Product Sourcing Groups under Catalogue.
        [PermissionModule::SourcingGroup, PermissionAction::View],

        // Coupons under Partner finance (D124).
        [PermissionModule::Coupon, PermissionAction::View],

        // The Content Library under Catalogue.
        [PermissionModule::ContentLibrary, PermissionAction::View],
        [PermissionModule::LearningCenter, PermissionAction::View],

        // Delivery settings under Shipments & Delivery. The link was gated on
        // this key but the key was never shipped, so it stayed hidden for
        // everyone, Super Admin included.
        [PermissionModule::DeliverySettings, PermissionAction::View],

        // Fraud protection under Orders (D47). A Partner sees a customer's history on
        // their own orders and holds none of this.
        [PermissionModule::FraudProtection, PermissionAction::View],

        // Admin → Settings → Wholesale order settings (D116).
        [PermissionModule::Wholesale, PermissionAction::View],

        // Three more links gated on abilities that were never shipped (found
        // by NavigationPermissionsTest): Shipments, Integrations and the
        // account verification settings.
        [PermissionModule::Courier, PermissionAction::View],
        // Steadfast's keys and callback details, under Settings.
        [PermissionModule::Courier, PermissionAction::ManageIntegrations],
        [PermissionModule::Integration, PermissionAction::View],
        // The nightly database backup (D97).
        [PermissionModule::Backup, PermissionAction::View],
        [PermissionModule::Account, PermissionAction::ManageSettings],

        // Opening a Client/Partner or Supplier account on someone's behalf.
        [PermissionModule::Account, PermissionAction::Create],
        [PermissionModule::Supplier, PermissionAction::Create],
    ];

    /**
     * The session messages a controller flashes, in the toast every page already shows.
     *
     * {@see self::TOAST_KEYS} are what the controllers here write --
     * `back()->with('success', ...)` and the like, some 170 of them -- and
     * nothing on the page read them, so every one of those confirmations was
     * silently dropped. They are handed to the page as the `toast` flash the
     * frontend listens for (`use-flash-toast`), for this request only. A
     * controller that sets a toast of its own keeps it.
     */
    public function handle(Request $request, Closure $next)
    {
        $this->surfaceFlashedMessage($request);

        return parent::handle($request, $next);
    }

    /** Session keys turned into a toast, most urgent first; the toast's type is the key. */
    public const TOAST_KEYS = ['error', 'warning', 'success', 'info'];

    protected function surfaceFlashedMessage(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $session = $request->session();
        $flash = $session->get(SessionKey::FLASH_DATA, []);

        if (! is_array($flash) || array_key_exists('toast', $flash)) {
            return;
        }

        foreach (self::TOAST_KEYS as $type) {
            $message = $session->get($type);

            if (is_string($message) && trim($message) !== '') {
                $session->now(SessionKey::FLASH_DATA, [...$flash, 'toast' => ['type' => $type, 'message' => $message]]);

                return;
            }
        }
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Every page of a Partner's website notes it, so the menu reopens the
        // website last worked on — whatever the page itself sends.
        if ($request->routeIs('websites.*')) {
            WebsiteShortcutController::remember($request);
        }

        /*
         * One identity per request: the guard the route asked for.
         *
         * A browser can hold a staff session and a Supplier session at the same
         * time, each on its own guard. `auth:supplier` makes `supplier` the
         * default guard for the request (Authenticate calls `shouldUse()`), and
         * `auth` makes `web` the default; that is how the route says which person
         * it is for. The shell then shares only that person — otherwise a Supplier
         * page would carry the staff member's profile, notifications and realtime
         * channel (and a staff page the Supplier's), purely because both sessions
         * happen to exist (D25).
         *
         * The guards are always named explicitly: a bare `user()` would hand a
         * Supplier to code that only understands `App\Models\User`.
         */
        $onSupplierPortal = Auth::getDefaultDriver() === 'supplier';
        $user = $onSupplierPortal ? null : $request->user('web');

        return [
            ...parent::share($request),
            'name' => config('app.name'),

            /*
             * The brand images, as addresses a browser can load — the one
             * contract every layout and the document head read, for guests and
             * signed-in people alike. Never a storage path.
             */
            'branding' => fn () => $this->branding->toArray(),

            'auth' => [
                // The person, plus the address of their profile photo (null shows initials).
                'user' => $user === null ? null : [...$user->toArray(), 'avatar' => $user->avatarUrl()],
            ],

            /*
             * The signed-in Supplier (D25), if any — a separate identity from
             * `auth.user`, on its own guard. Only what the portal shell needs;
             * never the password, payout detail or any confidential figure.
             */
            'supplierAccount' => fn () => $onSupplierPortal || $user === null ? $this->supplierAccount($request) : null,
            /*
             * Set only while an administrator is looking at a partner's or a
             * Supplier's dashboard (see DashboardAccessController): the banner
             * every layout shows, with the one way out.
             */
            'impersonation' => fn () => $this->impersonation($request, $onSupplierPortal, $user),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',

            /*
             * One account, shared as a fact rather than a choice (D1).
             *
             * This replaces the starter kit's `currentTeam` plus `teams` pair.
             * There is no list, because a person belongs to one business account
             * and cannot switch; sending a list is what makes a front end build
             * a switcher for it.
             */
            'account' => fn () => $user === null
                ? null
                : AccountContext::forUser($user, $this->allowance, $this->entitlements),
            /*
             * A Partner's own websites, for switching between them on a website's
             * pages (D68): only on those pages, and only the account's own.
             */
            'website_switcher' => function () use ($user, $request): ?array {
                if ($user === null || ! $request->routeIs('websites.*') || $user->businessAccount === null) {
                    return null;
                }

                return WebsiteShortcutController::switcherFor((int) $user->businessAccount->id);
            },
            // Whether the switcher offers adding a website: only with room in the package.
            /*
             * The stepper and the next thing to do, on each page of setting up
             * an account: every step opens with the progress bar at its top
             * (Project Owner, 2026-12-23). Null everywhere else, and once the
             * account is activated.
             */
            'onboarding' => function () use ($user, $request): ?array {
                $account = $user?->businessAccount;

                if ($account === null || ! $account->status->isOnboarding() || ! $request->routeIs(self::ONBOARDING_PAGES)) {
                    return null;
                }

                return app(OnboardingProgress::class)->outline($account);
            },
            'website_can_add' => fn (): bool => $user !== null && $request->routeIs('websites.*') && $user->businessAccount !== null
                && WebsiteShortcutController::canAdd($user->businessAccount),
            'locale' => [
                'current' => App::getLocale(),
                'direction' => Locale::parse(App::getLocale())->direction(),
                'available' => Locale::options(),
            ],
            /*
             * Every line of the interface, sent once and kept by the browser from
             * page to page: it was 99% of what each click brought, and most of the
             * work of answering it (2026-12-18). Another language, or a release that
             * changes a line, is another key, so it is sent again.
             */
            'translations' => Inertia::once(fn () => new InterfaceLines($this->translations(App::getLocale())))
                ->as(InterfaceLines::key(App::getLocale())),
            'permissions' => fn () => $this->navigationPermissions($user),

            // Whether an order's "Check customer history" is offered (D47): always
            // to staff, to a Partner while staff leave it on. The route refuses.
            'customerHistory' => fn () => $user !== null && ($user->businessAccount === null || app(RiskSettings::class)->on('partner_history')),

            /*
             * The header bell (§33.2, D20).
             *
             * Lazy, so the query runs once per full page load rather than on
             * every partial reload — a notification arriving mid-session is not
             * urgent enough to pay for on every filter change.
             */
            'notifications' => fn () => $user === null
                ? []
                : $this->notifications->forUser($user),
            'unreadNotificationCount' => fn () => $user === null
                ? 0
                : $this->notifications->unreadCountFor($user),

            /*
             * The private WebSocket channel this person may listen on — their
             * own, whichever guard they are signed in through. The socket only
             * ever nudges the page to reload; see `NotificationsChanged`.
             */
            'realtimeChannel' => fn () => match (true) {
                $user !== null => NotificationsChanged::channelFor($user),
                $request->user('supplier') instanceof Supplier => NotificationsChanged::channelFor($request->user('supplier')),
                default => null,
            },
        ];
    }

    /**
     * @return array{kind: string, name: string}|null
     */
    protected function impersonation(Request $request, bool $onSupplierPortal, ?User $user): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $session = $request->session();

        if ($onSupplierPortal) {
            $supplier = $request->user('supplier');

            return $session->has('impersonation.supplier_by') && $supplier instanceof Supplier
                ? ['kind' => 'supplier', 'name' => $supplier->business_name]
                : null;
        }

        return $session->has('impersonation.admin_id') && $user !== null
            ? ['kind' => 'partner', 'name' => $user->name]
            : null;
    }

    /**
     * @return array{business_name: string, reference: string, status: string, status_label: string, operational: bool, unread_notifications: int}|null
     */
    protected function supplierAccount(Request $request): ?array
    {
        $supplier = $request->user('supplier');

        // Only a Supplier is ever described here, whatever the guard holds.
        if (! $supplier instanceof Supplier) {
            return null;
        }

        return [
            'business_name' => $supplier->business_name,
            'reference' => $supplier->reference,
            'status' => $supplier->status->value,
            'status_label' => $supplier->status->label(),
            'operational' => $supplier->isOperational(),
            'unread_notifications' => $supplier->unreadNotifications()->count(),
        ];
    }

    /**
     * The abilities the navigation gates on.
     *
     * An explicit short list, not the user's whole permission set. Shipping all
     * 161 would put the entire access model in the browser on every page load
     * for the sake of a handful of menu entries — and hiding a link is only a
     * convenience anyway. The policy on the route is what actually refuses.
     *
     * **A key missing from this list hides its link silently.** The browser
     * reads `permissions['payment.view']`, an absent key is `undefined`, and
     * `undefined` is falsy — so forgetting to add one here looks exactly like
     * not having the permission, with nothing failing anywhere. That is how
     * Billing rules, Payment gateways, Payments and SMS all became invisible to
     * a Super Admin who could open every one of them by typing the address.
     *
     * `tests/Feature/Ui/NavigationPermissionsTest.php` now reads the keys the
     * navigation actually asks for and fails if one is not shipped, so the next
     * screen cannot go missing the same way.
     *
     * @return array<string, bool>
     */
    protected function navigationPermissions(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $permissions = [];

        foreach (self::NAVIGATION_ABILITIES as [$module, $action]) {
            $name = PermissionCatalogue::name($module, $action);

            $permissions[$name] = $user->can($name);
        }

        return $permissions;
    }

    /**
     * The translation lines for the active locale.
     *
     * Sent as a lazy prop so it is resolved once per full page load rather than on
     * every partial reload. Missing lines fall back to English rather than
     * rendering a raw key at the user (decision D6).
     *
     * @return array<string, mixed>
     */
    protected function translations(string $locale): array
    {
        $fallback = $this->loadTranslations(Locale::default()->value);

        if ($locale === Locale::default()->value) {
            return $fallback;
        }

        return array_replace_recursive($fallback, $this->loadTranslations($locale));
    }

    /**
     * @return array<string, mixed>
     */
    protected function loadTranslations(string $locale): array
    {
        $path = lang_path($locale);

        if (! File::isDirectory($path)) {
            return [];
        }

        $lines = [];

        foreach (File::files($path) as $file) {
            if ($file->getExtension() === 'php') {
                $lines[$file->getFilenameWithoutExtension()] = require $file->getPathname();
            }
        }

        return $lines;
    }
}
