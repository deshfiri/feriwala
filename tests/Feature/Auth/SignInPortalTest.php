<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Models\AccountInvitation;
use App\Domain\Audit\Models\ErrorReport;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Models\User;
use App\Notifications\Account\IdentityUnlocked;
use App\Notifications\Account\NewDeviceSignIn;
use App\Notifications\Account\PasswordChanged;
use App\Support\Security\LoginThrottle;
use App\Support\Security\SignInPortal;
use Carbon\CarbonInterval;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SoftwarePasskey;

/*
 * Every panel has its own sign-in page (D69): Partners at `/login`, Banij's
 * staff at `/admin/login`, Vendors at `/vendor/login`. They look the same, and
 * each admits only its own people. Partners and staff share one table, so for
 * those two the page is the whole difference: the wrong one has to be no way
 * in, and must not give away why.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->partner = User::factory()
        ->withBusinessAccount(fn ($account) => $account->active())
        ->create();

    $this->staff = testPlatformStaff(PlatformRole::CustomerSupport);

    $this->vendor = Supplier::factory()->create();
});

/**
 * One password sign-in, from the page it would be made on.
 */
function signInPortalAttempt(string $page, string $email, string $password = 'password'): TestResponse
{
    return test()->from(route($page))->post(route("{$page}.store"), [
        'email' => $email,
        'password' => $password,
    ]);
}

/**
 * A passkey the person added on their own Security page. Nobody is left signed
 * in afterwards.
 */
function signInPortalPasskeyOf(User|Supplier $person): SoftwarePasskey
{
    $passkey = new SoftwarePasskey;
    $theirs = $person instanceof Supplier ? 'supplier.' : '';

    if ($person instanceof Supplier) {
        signInPortalAttempt('supplier.login', $person->email)->assertSessionHasNoErrors();
    } else {
        test()->actingAs($person, 'web')->withSession(['auth.password_confirmed_at' => time()]);
    }

    $options = test()->getJson(route("{$theirs}passkey.registration-options"))->assertOk()->json('options');
    test()->postJson(route("{$theirs}passkey.store"), ['name' => 'Laptop', 'credential' => $passkey->register($options)])->assertOk();

    test()->flushSession();
    Auth::forgetGuards();

    return $passkey;
}

/**
 * The question a sign-in page asks a passkey. '' is the Partner's page.
 *
 * @return array<string, mixed>
 */
function signInPortalPasskeyChallenge(string $page): array
{
    return test()->getJson(route("{$page}passkey.login-options"))->assertOk()->json('options');
}

it('shows everybody the same screen, under their own name', function (string $page, string $portal) {
    $this->get(route($page))
        ->assertOk()
        ->assertInertia(fn (Assert $inertia) => $inertia
            ->component('auth/login')
            ->where('portal', $portal)
            ->where('canResetPassword', true),
        );
})->with([
    'Partners' => ['login', 'partner'],
    'staff' => ['admin.login', 'admin'],
    'Vendors' => ['supplier.login', 'supplier'],
]);

it('shows everybody the same forgot-password screen', function (string $page, string $portal) {
    $this->get(route($page))
        ->assertOk()
        ->assertInertia(fn (Assert $inertia) => $inertia
            ->component('auth/forgot-password')
            ->where('portal', $portal),
        );
})->with([
    'Partners' => ['password.request', 'partner'],
    'staff' => ['admin.password.request', 'admin'],
    'Vendors' => ['supplier.password.request', 'supplier'],
]);

describe('signing in with a password', function () {
    it('lets each person in on their own page', function () {
        signInPortalAttempt('login', $this->partner->email)
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->partner);

        Auth::guard('web')->logout();

        signInPortalAttempt('admin.login', $this->staff->email)
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->staff);
    });

    it('refuses staff on the Partner page, exactly as it refuses a stranger', function () {
        $stranger = signInPortalAttempt('login', 'nobody@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        // The right password changes nothing.
        $staff = signInPortalAttempt('login', $this->staff->email)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        expect($staff->getStatusCode())->toBe($stranger->getStatusCode())
            ->and(array_keys($staff->headers->all()))->toBe(array_keys($stranger->headers->all()));
        $this->assertGuest();
    });

    it('refuses a Partner on the admin page the same way', function () {
        signInPortalAttempt('admin.login', $this->partner->email)
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    });

    it('treats somebody with a business and a staff role as staff', function () {
        // Their session could open the admin panel, so it is made on that page.
        $this->partner->assignRole(PlatformRole::CustomerSupport->value);

        signInPortalAttempt('login', $this->partner->email)->assertSessionHasErrors('email');
        $this->assertGuest();

        signInPortalAttempt('admin.login', $this->partner->email)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->partner);
    });

    it('gives nobody their old page back by changing the case of the address', function () {
        signInPortalAttempt('login', mb_strtoupper($this->staff->email))
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    });

    it('starts no second-factor step from the wrong page', function () {
        // Reaching the code screen would confirm the address and the password.
        $manager = testPlatformStaff(PlatformRole::KycManager);

        signInPortalAttempt('login', $manager->email)
            ->assertRedirect(route('login'))
            ->assertSessionMissing('login.id');

        signInPortalAttempt('admin.login', $manager->email)
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('login.id', $manager->id);
    });

    it('reports a refusal as a failed sign-in by nobody in particular', function () {
        // As for an unknown address: whoever listens learns no more than that.
        Event::fake([Failed::class]);

        signInPortalAttempt('login', $this->staff->email);

        Event::assertDispatched(Failed::class, fn (Failed $event) => $event->guard === 'web'
            && $event->user === null
            && $event->credentials['email'] === $this->staff->email);
    });

    it('takes somebody already signed in on to their own panel', function (string $page, string $who, string $guard) {
        $this->actingAs($this->{$who}, $guard);

        $this->get(route($page))->assertRedirect($who === 'vendor' ? route('supplier.dashboard') : route('dashboard'));
        $this->post(route("{$page}.store"), ['email' => 'nobody@example.com', 'password' => 'x'])->assertSessionHasNoErrors();
    })->with([
        'a Partner' => ['login', 'partner', 'web'],
        'staff' => ['admin.login', 'staff', 'web'],
        'a Vendor' => ['supplier.login', 'vendor', 'supplier'],
    ]);

    it('counts tries on both pages together', function () {
        foreach (range(1, LoginThrottle::IDENTITY_ATTEMPTS) as $ignored) {
            signInPortalAttempt('login', $this->staff->email);
        }

        // Guessing on one page has used up the tries on the other.
        $this->postJson(route('admin.login.store'), [
            'email' => $this->staff->email,
            'password' => 'password',
        ])->assertTooManyRequests();
    });

    it('takes as long to refuse an unknown address as a wrong password', function (string $page, string $who) {
        config(['auth.timebox_duration' => 5_000_000]);
        Sleep::fake();
        $waits = [];
        Sleep::whenFakingSleep(function (CarbonInterval $duration) use (&$waits) {
            $waits[] = $duration->totalMicroseconds;
        });

        $email = match ($who) {
            'partner' => $this->partner->email,
            'staff' => $this->staff->email,
            'vendor' => $this->vendor->email,
            default => 'nobody@example.com',
        };

        signInPortalAttempt($page, $email, 'wrong-password')->assertSessionHasErrors('email');

        // Whatever the work took, the rest of the five seconds is waited out. The
        // session guard boxes its own attempt as well (Laravel 13.4x); on a real
        // clock the outer box then finds the time already spent, and nobody waits
        // twice. A fake clock never moves, so each box asks for its own wait.
        expect($waits)->not->toBeEmpty()
            ->and(max($waits))->toBeLessThanOrEqual(5_000_000)
            ->and(count($waits))->toBeLessThanOrEqual(2);
    })->with(['login', 'admin.login', 'supplier.login'])->with(['partner', 'staff', 'vendor', 'nobody']);

    it('does not keep somebody who got in waiting', function () {
        config(['auth.timebox_duration' => 5_000_000]);
        Sleep::fake();

        signInPortalAttempt('admin.login', $this->staff->email)->assertSessionHasNoErrors();

        Sleep::assertNeverSlept();
    });
});

describe('signing in with a passkey', function () {
    it('lets each person in on their own page only', function (string $page, string $who, bool $admitted) {
        $passkey = signInPortalPasskeyOf($this->{$who});

        $response = $this->postJson(route("{$page}passkey.login"), [
            'credential' => $passkey->sign(signInPortalPasskeyChallenge($page)),
        ]);

        if ($admitted) {
            $response->assertOk();
            $this->assertAuthenticatedAs($this->{$who}, $who === 'vendor' ? 'supplier' : 'web');

            return;
        }

        $response->assertUnprocessable()->assertJsonValidationErrors('credential');
        $this->assertGuest('web');
        $this->assertGuest('supplier');
    })->with([
        'a Partner on the Partner page' => ['', 'partner', true],
        'a Partner on the admin page' => ['admin.', 'partner', false],
        'a Partner on the Vendor page' => ['supplier.', 'partner', false],
        'staff on the admin page' => ['admin.', 'staff', true],
        'staff on the Partner page' => ['', 'staff', false],
        'staff on the Vendor page' => ['supplier.', 'staff', false],
        'a Vendor on the Vendor page' => ['supplier.', 'vendor', true],
        'a Vendor on the Partner page' => ['', 'vendor', false],
        'a Vendor on the admin page' => ['admin.', 'vendor', false],
    ]);

    it('says the same of a passkey from another page as of one nobody has', function (string $page, string $who) {
        $use = fn (SoftwarePasskey $passkey) => $this->postJson(route("{$page}passkey.login"), [
            'credential' => $passkey->sign(signInPortalPasskeyChallenge($page)),
        ])->assertUnprocessable()->json('errors.credential');

        $theirs = signInPortalPasskeyOf($this->{$who});

        expect($use($theirs))->toBe($use(new SoftwarePasskey));
    })->with([
        'staff on the Partner page' => ['', 'staff'],
        'a Partner on the admin page' => ['admin.', 'partner'],
        'a Partner on the Vendor page' => ['supplier.', 'partner'],
    ]);

    it('refuses nonsense in place of a passkey without calling it an error', function (string $page) {
        $this->postJson(route("{$page}passkey.login"), ['credential' => ['id' => ['a', 'list']]])->assertUnprocessable();

        expect(ErrorReport::query()->count())->toBe(0);
    })->with(['', 'admin.', 'supplier.']);

    it('limits how often one passkey may be tried', function (string $page) {
        $try = fn () => $this->postJson(route("{$page}passkey.login"), ['credential' => ['id' => 'the-same-one']]);

        foreach (range(1, 10) as $ignored) {
            $try()->assertUnprocessable();
        }

        $try()->assertTooManyRequests();
    })->with(['admin.', 'supplier.']);

    it('tells somebody already signed in to refresh, when they use an old page', function () {
        $this->actingAs($this->staff, 'web')
            ->getJson(route('admin.passkey.login-options'))
            ->assertConflict()
            ->assertJson(['message' => __('auth.already_signed_in')]);
    });

    it('refuses an answer to an earlier question without calling it an error', function (string $page, string $who) {
        $passkey = signInPortalPasskeyOf($this->{$who});

        $earlier = signInPortalPasskeyChallenge($page);
        signInPortalPasskeyChallenge($page);

        $this->postJson(route("{$page}passkey.login"), ['credential' => $passkey->sign($earlier)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');

        $this->assertGuest('web');
        $this->assertGuest('supplier');
        // Staff are not sent an error report about it either.
        expect(ErrorReport::query()->count())->toBe(0);
    })->with([
        'the Partner page' => ['', 'partner'],
        'the admin page' => ['admin.', 'staff'],
        'the Vendor page' => ['supplier.', 'vendor'],
    ]);
});

describe('finding the right page again', function () {
    it('asks a guest to sign in on the page of the panel they opened', function (string $route, string $page) {
        $this->get(route($route))->assertRedirect(route($page));
    })->with([
        'a Partner page' => ['dashboard', 'login'],
        'an admin page' => ['admin.dashboard', 'admin.login'],
        'a Vendor page' => ['supplier.dashboard', 'supplier.login'],
        'just /admin' => ['admin.home', 'admin.login'],
        'just /vendor' => ['supplier.home', 'supplier.login'],
        'a page staff and Partners share' => ['profile.edit', 'login'],
        'the bare address' => ['home', 'login'],
    ]);

    it('remembers the page in a browser staff have used', function () {
        $signedIn = signInPortalAttempt('admin.login', $this->staff->email);
        $cookie = $signedIn->getCookie('sign_in_portal');

        expect($cookie?->getValue())->toBe(SignInPortal::Admin->value)
            ->and($cookie->isHttpOnly())->toBeTrue();

        // The session has run out; the browser's cookie has not.
        $this->flushSession();
        Auth::forgetGuards();

        $this->withCookie('sign_in_portal', $cookie->getValue())
            ->get(route('profile.edit'))
            ->assertRedirect(route('admin.login'));
    });

    it('opens the Partner page at the bare address and at /login, whoever signed in there before', function () {
        $this->withCookie('sign_in_portal', SignInPortal::Admin->value);

        $this->get(route('home'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('portal', 'partner'));
    });

    it('returns a Vendor to the page that asked them to sign in, when it was theirs', function () {
        $this->get(route('supplier.wallet.show'))->assertRedirect(route('supplier.login'));
        signInPortalAttempt('supplier.login', $this->vendor->email)->assertRedirect(route('supplier.wallet.show'));
    });

    it('does not send a Vendor who tried a Partner\'s page first back to it', function () {
        // They would be asked to sign in all over again, on a page that refuses them.
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        signInPortalAttempt('supplier.login', $this->vendor->email)->assertRedirect(route('supplier.dashboard'));
    });

    it('returns staff whose sign-in ran out before the code to their own page', function () {
        $manager = testPlatformStaff(PlatformRole::KycManager);

        $challenge = signInPortalAttempt('admin.login', $manager->email)->assertRedirect(route('two-factor.login'));
        $this->flushSession();

        $this->withCookie('sign_in_portal', (string) $challenge->getCookie('sign_in_portal')?->getValue())
            ->get(route('two-factor.login'))
            ->assertRedirect(route('admin.login'));
    });

    it('notes the page of somebody who was signed in before there was one to note', function (string $who, string $portal) {
        $opened = $this->actingAs($this->{$who}, 'web')->get(route('profile.edit'))->assertOk();

        expect($opened->getCookie('sign_in_portal')?->getValue())->toBe($portal);
    })->with([['partner', 'partner'], ['staff', 'admin']]);

    it('asks for a Partner on the pages only they have, whoever used the browser last', function () {
        $invitation = AccountInvitation::factory()->create([
            'business_account_id' => $this->partner->businessAccount->id,
            'email' => 'joiner@example.com',
            'invited_by' => $this->partner->id,
        ]);

        foreach ([route('dashboard'), route('orders.index'), route('staff.invitation.show', $invitation->token)] as $page) {
            $this->withCookie('sign_in_portal', SignInPortal::Admin->value)->get($page)->assertRedirect(route('login'));
        }
    });

    it('opens a confirmation link on the page of whoever it was sent to', function (string $who, string $page) {
        $user = $this->{$who};
        $link = fn (array $changes = []) => URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id, 'hash' => sha1($user->email), ...$changes,
        ]);

        $this->get($link())->assertRedirect(route($page));

        // Only to somebody who holds the link: the number alone tells nothing.
        $this->get(str_replace('signature=', 'signature=0', $link()))->assertRedirect(route('login'));
    })->with([['partner', 'login'], ['staff', 'admin.login']]);

    it('sends people to their own panel, whichever address they tried first', function () {
        // A Partner who typed the admin address, and staff who typed the Vendor's.
        $this->get(route('admin.home'))->assertRedirect(route('admin.login'));
        signInPortalAttempt('login', $this->partner->email)->assertRedirect(route('dashboard', absolute: false));

        Auth::guard('web')->logout();
        $this->get(route('supplier.home'))->assertRedirect(route('supplier.login'));
        signInPortalAttempt('admin.login', $this->staff->email)->assertRedirect(route('admin.dashboard', absolute: false));
    });

    it('still returns people to the page of their own they were asked to sign in for', function () {
        $this->get(route('admin.settings'))->assertRedirect(route('admin.login'));
        signInPortalAttempt('admin.login', $this->staff->email)->assertRedirect(route('admin.settings'));

        Auth::guard('web')->logout();
        $this->get(route('subscription.show'))->assertRedirect(route('login'));
        signInPortalAttempt('login', $this->partner->email)->assertRedirect(route('subscription.show'));
    });

    it('returns staff to their own page from a button pressed after the session ran out', function () {
        $this->withCookie('sign_in_portal', SignInPortal::Admin->value);

        $this->post(route('logout'))->assertRedirect(route('admin.login'));

        // "Return to admin", pressed in a Partner's dashboard left open overnight.
        config(['app.debug' => false]);
        $this->post(route('impersonation.stop'))->assertForbidden()->assertSee(route('admin.login'), escape: false);
    });

    it('opens the admin panel to staff who also own a business', function () {
        // The admin page is the only one that admits them, and what they asked for.
        $this->partner->assignRole(PlatformRole::CustomerSupport->value);

        signInPortalAttempt('admin.login', $this->partner->email)->assertRedirect(route('admin.dashboard', absolute: false));
    });

    it('returns staff to their own page when the Partner they were viewing is locked out', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->partner->forceFill(['identity_status' => UserStatus::Suspended])->save();

        $this->actingAs($admin, 'web')->get(DashboardAccessController::partnerLink($this->partner->businessAccount, $admin));
        $this->get(route('dashboard'))->assertRedirect(route('admin.login'));
    });

    it('never lets the remembered page open a door', function () {
        // It picks the page that is shown. Who may sign in is checked on its own.
        $this->withCookie('sign_in_portal', SignInPortal::Admin->value);

        signInPortalAttempt('admin.login', $this->partner->email)->assertSessionHasErrors('email');
        signInPortalAttempt('login', $this->staff->email)->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('portal', 'partner'));
    });

    it('reads anything else in the cookie as a Partner', function () {
        $this->withCookie('sign_in_portal', 'supplier')->get(route('profile.edit'))->assertRedirect(route('login'));
    });

    it('returns each person to their own page when they sign out', function (string $who, string $page) {
        // The browser last remembers somebody else, who shares the computer.
        $this->withCookie('sign_in_portal', $who === 'staff' ? 'partner' : 'admin')
            ->actingAs($this->{$who})
            ->post(route('logout'))
            ->assertRedirect(route($page));

        $this->assertGuest();
    })->with([
        'a Partner' => ['partner', 'login'],
        'staff' => ['staff', 'admin.login'],
    ]);

    it('returns staff who sign out of a Partner\'s dashboard to their own page', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)
            ->get(DashboardAccessController::partnerLink($this->partner->businessAccount, $admin))
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->partner);

        $signedOut = $this->post(route('logout'))->assertRedirect(route('admin.login'));

        expect($signedOut->getCookie('sign_in_portal')?->getValue())->toBe(SignInPortal::Admin->value);
    });

    it('sends a suspended member of staff to the admin page', function () {
        $this->staff->forceFill(['identity_status' => UserStatus::Suspended])->save();

        $this->actingAs($this->staff)->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
    });

    it('sends each person to the page their new password works on', function (string $who, string $page) {
        $user = $this->{$who};

        $this->post(route('password.update'), [
            'token' => Password::broker('users')->createToken($user),
            'email' => $user->email,
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
        ])->assertSessionHasNoErrors()->assertRedirect(route($page));
    })->with([
        'a Partner' => ['partner', 'login'],
        'staff' => ['staff', 'admin.login'],
    ]);

    it('links messages about a sign-in to the page it works on', function () {
        $link = fn (object $message, User $user) => $message->toMail($user)->actionUrl;

        expect($link(new IdentityUnlocked, $this->staff))->toBe(route('admin.login'))
            ->and($link(new IdentityUnlocked, $this->partner))->toBe(route('login'));

        foreach ([new PasswordChanged, new NewDeviceSignIn('Chrome', null, 'now')] as $message) {
            expect($link($message, $this->staff))->toBe(route('admin.security'))
                ->and($link($message, $this->partner))->toBe(route('security.edit'));
        }

        // On a phone they have never signed in on, staff are asked on their own
        // page, and brought to the same Security page afterwards.
        $this->get(route('admin.security'))->assertRedirect(route('admin.login'));
        $this->actingAs($this->staff, 'web')->get(route('admin.security'))->assertRedirect(route('security.edit'));
    });

    it('offers the right sign-in from an error message', function (string $page, string $login) {
        config(['app.debug' => false]);

        $this->get($page)->assertForbidden()->assertSee(route($login), escape: false);
    })->with(['the storefront API documentation, for staff' => ['/docs/storefront', 'admin.login']]);

    it('sends somebody with neither a business nor a role to their profile, not round in circles', function () {
        config(['app.debug' => false]);
        $this->actingAs(User::factory()->create(), 'web');

        // The "Dashboard" of somebody without a business, from their own menu.
        $this->get(route('admin.dashboard'))->assertRedirect(route('profile.edit'));

        // And the way on from a page that refuses them.
        $this->get(route('support.index'))
            ->assertForbidden()
            ->assertSee(route('profile.edit'), escape: false)
            ->assertDontSee(route('admin.dashboard'), escape: false);
    });
});

describe('the admin pages with no permission of their own', function () {
    it('are closed to a Partner', function (string $route) {
        $this->actingAs($this->partner)->get(route($route))->assertForbidden();
    })->with(['admin.dashboard', 'admin.settings']);

    it('are open to staff, whatever their role', function (string $route) {
        $this->actingAs($this->staff)->get(route($route))->assertOk();
    })->with(['admin.dashboard', 'admin.settings']);
});

it('does not say whether an address has an account when a made-up reset link is used', function (string $route) {
    $answer = fn (string $email) => $this->postJson(route($route), [
        'token' => 'made-up',
        'email' => $email,
        'password' => testStrongPassword(),
        'password_confirmation' => testStrongPassword(),
    ])->assertUnprocessable()->json('errors.email');

    expect($answer($this->partner->email))->toBe($answer('nobody@example.com'))
        ->and($answer($this->vendor->email))->toBe($answer('nobody@example.com'));
})->with(['password.update', 'supplier.password.update', 'mobile.v1.password.reset', 'mobile.v1.supplier.password.reset']);

it('does not say whether an address belongs to a Vendor when the app asks for a reset', function () {
    $answer = fn (string $email) => $this->postJson(route('mobile.v1.supplier.password.forgot'), ['email' => $email])->assertOk()->json('message');

    expect($answer($this->vendor->email))->toBe($answer('nobody@example.com'));
});

it('takes as long to refuse an unknown address in the app as a wrong password', function (string $route, string $who) {
    config(['auth.timebox_duration' => 5_000_000]);
    Sleep::fake();

    $this->postJson(route($route), [
        'email' => $who === 'nobody' ? 'nobody@example.com' : $this->{$who}->email,
        'password' => 'wrong-password',
        'device_name' => 'Phone',
    ])->assertUnprocessable();

    Sleep::assertSleptTimes(1);
})->with(['mobile.v1.auth.login', 'mobile.v1.supplier.auth.login'])->with(['partner', 'vendor', 'nobody']);

it('does not say whether an address belongs to a Vendor when a reset is asked for', function () {
    foreach ([$this->vendor->email, 'nobody@example.com'] as $email) {
        $this->from(route('supplier.password.request'))
            ->post(route('supplier.password.email'), ['email' => $email])
            ->assertRedirect(route('supplier.password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __(Password::RESET_LINK_SENT));
    }
});
