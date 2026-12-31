<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\EnsureBusinessAccountIsActivated;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * Nobody who asks for a page ends up on a dashboard without being told why
 * (2026-12-17).
 *
 * Settings → Appearance did that to all of Banij's staff: the page was not on the
 * list of pages that open without a business, so it sent them "home". To the
 * person it looked as if the page had been ignored, now and then, on any device.
 *
 * So this opens every page there is, as every kind of person there is. A new
 * page is in it by itself: nobody has to remember to add it.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::fake();
});

/** Where people are sent when they cannot have what they asked for. */
const LANDINGS = ['dashboard', 'admin.dashboard', 'supplier.dashboard', 'onboarding.status', 'profile.edit', 'login', 'admin.login', 'supplier.login'];

/**
 * The addresses that mean one of those places. Anything added here moves people,
 * so it needs a reason as good as these.
 */
const LEADS_THERE_ON_PURPOSE = [
    // The panels' bare addresses, and "home": everybody has their own.
    'home', 'admin.home', 'supplier.home', 'dashboard',
    // Somebody who has left a business holds nothing in the admin panel either.
    'admin.dashboard', 'admin.settings',
    // Settings opens on Profile.
    'profile.index',
    // Appearance moved to the top bar of every page (owner, 2026-12-27): its
    // old address opens Profile, so a bookmark does not end on an error.
    'appearance.edit',
    // A step already taken: nothing is left to confirm or to fill in.
    'verification.notice', 'verification.show', 'verification.mobile', 'supplier.verification.notice',
    'onboarding.details.edit', 'onboarding.business.edit', 'onboarding.review.show',
    // The page a suspended or closed account has: an open one is led home (D147, D148).
    'account.restricted', 'supplier.restricted',
    // Back from a payment page, with no payment to show.
    'checkout.return',
];

/** A sign-in page, which leads whoever is signed in already to their own panel. */
function isForGuests(RoutingRoute $route): bool
{
    return collect($route->gatherMiddleware())->contains(fn ($name) => is_string($name) && str_starts_with($name, 'guest'));
}

/** @return Collection<int, RoutingRoute> every page whose address needs nothing filled in */
function everyPage(): Collection
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array('GET', $route->methods(), true)
            && $route->getDomain() === null
            && in_array('web', $route->gatherMiddleware(), true)
            && ! str_contains(preg_replace('/\{\w+\?\}/', '', $route->uri()), '{'))
        ->values();
}

/** @return array{0: Authenticatable, 1: string} */
function somebody(string $who): array
{
    return match ($who) {
        'the main administrator' => [testPlatformStaff(PlatformRole::SuperAdmin), 'web'],
        'a support agent' => [testPlatformStaff(PlatformRole::CustomerSupport), 'web'],
        'a Partner' => [testBusinessAccount(AccountStatus::Active)->owner, 'web'],
        'a Partner still signing up' => [testBusinessAccount(AccountStatus::KycPending)->owner, 'web'],
        'somebody with neither a business nor a role' => [User::factory()->staff()->create(), 'web'],
        'a Vendor' => [Supplier::factory()->create(), 'supplier'],
    };
}

it('opens every page, or says why not', function (string $who) {
    [$person, $guard] = somebody($who);

    $landings = collect(LANDINGS)->map(fn (string $name) => route($name, absolute: false));
    $moved = [];
    $broken = [];

    foreach (everyPage() as $route) {
        $address = '/'.trim(preg_replace('/\{\w+\?\}/', '', $route->uri()), '/');

        $this->flushSession()->actingAs($person, $guard);
        // `actingAs()` makes the guard everybody's; a Vendor's is only the Vendor panel's.
        Auth::shouldUse('web');
        $response = $this->get($address);

        if ($response->getStatusCode() >= 500) {
            $broken[] = "{$address} ({$response->getStatusCode()})";
        }

        $to = parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);

        if (! $response->isRedirect() || ! $landings->contains($to) || $to === $address) {
            continue;
        }

        $told = collect([...HandleInertiaRequests::TOAST_KEYS, 'status', 'errors'])
            ->contains(fn (string $key) => session()->has($key));
        $anotherPanel = $guard === 'supplier'
            ? ! str_starts_with($address, '/vendor')
            : str_starts_with($address, '/vendor');

        if (! $told && ! $anotherPanel && ! isForGuests($route) && ! in_array($route->getName(), LEADS_THERE_ON_PURPOSE, true)) {
            $moved[] = "{$address} -> {$to}";
        }
    }

    expect($moved)->toBe([], "These pages move {$who} somewhere else without a word.")
        ->and($broken)->toBe([], "These pages break for {$who}.");
})->with([
    'the main administrator',
    'a support agent',
    'a Partner',
    'a Partner still signing up',
    'somebody with neither a business nor a role',
    'a Vendor',
]);

it('keeps staff where they are when a page belongs to a Partner', function () {
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $moved = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array('GET', $route->methods(), true)
            && EnsureBusinessAccountIsActivated::guards($route)
            && $route->getName() !== 'dashboard')
        ->reject(function (RoutingRoute $route) use ($staff) {
            $address = preg_replace('/\{\w+\??\}/', '01hzzzzzzzzzzzzzzzzzzzzzzz', $route->uri());

            return in_array($this->actingAs($staff)->get('/'.$address)->getStatusCode(), [403, 404], true);
        })
        ->map(fn (RoutingRoute $route) => $route->uri())
        ->values()
        ->all();

    expect($moved)->toBe([]);
});

it('tells staff which sign-in they are using, and where to go', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::CustomerSupport))
        ->get(route('orders.index'), ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
        ->assertForbidden()
        ->assertJsonPath('banijError.kind', 'wrong_account')
        ->assertJsonPath('banijError.reason', __('errors.partner_page_as_staff'))
        ->assertJsonPath('banijError.action.href', route('admin.dashboard'));
});

it('sends everybody who opens the old Appearance address to their profile, appearance being in the top bar (owner, 2026-12-27)', function (string $who) {
    [$person] = somebody($who);

    $this->actingAs($person)
        ->get(route('appearance.edit'))
        ->assertRedirect(route('profile.edit'));
})->with(['the main administrator', 'a support agent', 'a Partner', 'a Partner still signing up', 'somebody with neither a business nor a role']);

describe('after signing in', function () {
    it('brings staff back to the Appearance page that asked them to', function () {
        $staff = testPlatformStaff(PlatformRole::CustomerSupport);

        $this->withSession(['url.intended' => route('appearance.edit')])
            ->post(route('admin.login.store'), ['email' => $staff->email, 'password' => 'password'])
            ->assertRedirect(route('appearance.edit'));
    });

    it('does not end on a Partner\'s page that would refuse them', function () {
        $staff = testPlatformStaff(PlatformRole::CustomerSupport);

        $this->withSession(['url.intended' => route('orders.index')])
            ->post(route('admin.login.store'), ['email' => $staff->email, 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
    });

    it('still brings a Partner back to their own page', function () {
        $partner = testBusinessAccount(AccountStatus::Active)->owner;

        $this->withSession(['url.intended' => route('orders.index')])
            ->post(route('login.store'), ['email' => $partner->email, 'password' => 'password'])
            ->assertRedirect(route('orders.index'));
    });
});

it('carries the small script that speaks up when a page cannot draw itself', function (string $page) {
    $this->get(route($page))
        ->assertOk()
        ->assertSee('page-not-loaded', false)
        ->assertSee(__('errors.kinds.network.title'), false);
})->with(['login', 'admin.login', 'supplier.login']);
