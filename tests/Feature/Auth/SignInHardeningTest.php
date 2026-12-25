<?php

use App\Domain\Access\Actions\ManageCustomRole;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Supplier\Actions\SetSupplierPasswordByStaff;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\AddSecurityHeaders;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Symfony\Component\HttpFoundation\Response;

/*
 * Sign-in hardening (§6, §36): a stolen sign-in ends when the account holder
 * acts, guessing is limited per person rather than per request, and every
 * link and header Banij sends is its own.
 */

function signInHardeningPartner(): User
{
    return User::factory()->withBusinessAccount(fn ($account) => $account->active())->create();
}

describe('the app is signed out with everything else', function () {
    it('on a password reset, for partners and vendors alike', function () {
        $user = signInHardeningPartner();
        $user->createToken('Pixel 8');
        $supplier = Supplier::factory()->create();
        $supplier->createToken('Pixel 8');

        event(new PasswordReset($user));
        event(new PasswordReset($supplier));

        expect($user->tokens()->count())->toBe(0)
            ->and($supplier->tokens()->count())->toBe(0);
    });

    it('on a password change in the web settings', function () {
        $user = signInHardeningPartner();
        $user->createToken('Pixel 8');

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
        ])->assertSessionHasNoErrors();

        expect($user->tokens()->count())->toBe(0);
    });

    it('on "sign out other devices", remembered browsers included, while this one stays remembered', function () {
        $user = signInHardeningPartner();
        $user->createToken('Pixel 8');
        $user->forceFill(['remember_token' => 'stolen-remember-token'])->save();
        $recaller = Auth::guard('web')->getRecallerName();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie($recaller, $user->id.'|stolen-remember-token|x')
            ->delete(route('security.sessions.purge'))
            ->assertRedirect()
            ->assertCookie($recaller);

        $user->refresh();

        expect($user->tokens()->count())->toBe(0)
            ->and($user->getRememberToken())->not->toBe('stolen-remember-token');
    });

    it('on a vendor\'s own password change in the panel', function () {
        $supplier = Supplier::factory()->create();
        $supplier->createToken('Pixel 8');

        $this->actingAs($supplier, 'supplier')
            ->withSession(['supplier.password_confirmed_at' => time()])
            ->put(route('supplier.security.password.update'), [
                'current_password' => 'password',
                'password' => testStrongPassword(),
                'password_confirmation' => testStrongPassword(),
            ]);

        expect($supplier->fresh()->tokens()->count())->toBe(0);
    });
});

describe('a vendor who owes a new password', function () {
    it('is signed out of the app when staff ask for one', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $supplier = Supplier::factory()->create();
        $supplier->createToken('Pixel 8');

        app(SetSupplierPasswordByStaff::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $supplier, null, true, 'Signed in from somewhere unknown.');

        expect($supplier->tokens()->count())->toBe(0);
    });

    it('changes it in the app before anything else', function () {
        $supplier = Supplier::factory()->create(['must_change_password' => true]);

        $token = $this->postJson(route('mobile.v1.supplier.auth.login'), [
            'email' => $supplier->email, 'password' => 'password', 'device_name' => 'Pixel 8',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson(route('mobile.v1.supplier.dashboard'))
            ->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        $this->withToken($token)->getJson(route('mobile.v1.supplier.auth.me'))
            ->assertOk()
            ->assertJsonPath('data.must_change_password', true);

        $this->withToken($token)->putJson(route('mobile.v1.supplier.security.password.update'), [
            'current_password' => 'password',
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
        ])->assertSuccessful();

        $this->withToken($token)->getJson(route('mobile.v1.supplier.dashboard'))->assertOk();
    });
});

describe('guessing is limited per person', function () {
    it('lets five wrong app codes end the sign-in, and a fresh sign-in buys no more', function () {
        $user = User::factory()->withTwoFactor()->create();
        $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->andReturn(false);
        $login = fn (): string => $this->postJson(route('mobile.v1.auth.login'), [
            'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel 8',
        ])->json('challenge_token');
        $guess = fn (string $challenge) => $this->postJson(route('mobile.v1.auth.two-factor-challenge'), [
            'challenge_token' => $challenge, 'code' => '000000', 'device_name' => 'Pixel 8',
        ]);

        // Three on one sign-in, two on a new one: five for the person.
        $first = $login();
        foreach (range(1, 3) as $try) {
            $guess($first)->assertUnprocessable();
        }

        $second = $login();
        foreach (range(1, 2) as $try) {
            $guess($second)->assertUnprocessable();
        }

        $guess($login())->assertTooManyRequests();

        // A minute on, the limit has passed; the fifth wrong code ends the first sign-in for good.
        $this->travel(61)->seconds();
        $guess($first)->assertUnprocessable()->assertJsonValidationErrors('code');
        $guess($first)->assertUnprocessable()->assertJsonValidationErrors('code');
        $guess($first)->assertUnprocessable()->assertJsonValidationErrors('challenge_token');
    });

    it('counts a vendor\'s number written any way as one person', function () {
        $supplier = Supplier::factory()->create(['mobile' => '+8801712345678']);

        foreach (['01712345678', '+8801712345678', '8801712345678', '01712-345678', '01712 345678'] as $written) {
            $this->postJson(route('mobile.v1.supplier.auth.login'), [
                'email' => $written, 'password' => 'not-the-password', 'device_name' => 'Pixel 8',
            ])->assertUnprocessable();
        }

        $this->postJson(route('mobile.v1.supplier.auth.login'), [
            'email' => '008801712345678', 'password' => 'password', 'device_name' => 'Pixel 8',
        ])->assertTooManyRequests();

        expect($supplier->tokens()->count())->toBe(0);
    });

    it('limits sign-ups and reset links from one address', function (string $route) {
        foreach (range(1, 10) as $try) {
            expect($this->post(route($route), [])->getStatusCode())->not->toBe(Response::HTTP_TOO_MANY_REQUESTS);
        }

        $this->post(route($route), [])->assertTooManyRequests();
    })->with(['register.store', 'password.email']);
});

it('asks a second factor of a custom role that can do something sensitive', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
    app(ManageCustomRole::class)->create($superAdmin, 'document_checker', null, ['kyc.view_kyc_documents'], 'Checks identity documents.');
    app(ManageCustomRole::class)->create($superAdmin, 'access_reader', null, ['access.view'], 'Reads the role list.');

    $checker = User::factory()->create();
    $checker->assignRole('document_checker');
    $reader = User::factory()->create();
    $reader->assignRole('access_reader');

    expect($checker->fresh()->requiresTwoFactorAuthentication())->toBeTrue()
        ->and($reader->fresh()->requiresTwoFactorAuthentication())->toBeFalse();
});

it('sends a reset link on Banij\'s own address, whatever host the request named', function () {
    Notification::fake();
    $user = signInHardeningPartner();

    $this->post('http://not-banij.example/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $link = $notification->toMail($user)->actionUrl;

        return str_starts_with($link, rtrim((string) config('app.url'), '/').'/reset-password/')
            && ! str_contains($link, 'not-banij.example');
    });
});

describe('every answer', function () {
    it('carries the browser\'s safety headers, and no HTTPS-only promise outside production', function () {
        $this->get(route('login'))
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');
    });

    it('promises HTTPS-only in production, and keeps a header an answer set itself', function () {
        app()->detectEnvironment(fn () => 'production');
        config(['app.url' => 'https://hub.banij.co']);

        $answer = (new AddSecurityHeaders)->handle(Request::create('/'), fn () => new Response('', 200, ['Referrer-Policy' => 'no-referrer']));

        expect($answer->headers->get('Strict-Transport-Security'))->toBe('max-age='.AddSecurityHeaders::HSTS_SECONDS)
            ->and($answer->headers->get('Referrer-Policy'))->toBe('no-referrer');
    });

    it('believes Cloudflare about who the visitor is, and nobody else', function () {
        Route::get('/_signin-hardening-ip', fn (Request $request) => $request->ip());

        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->get('/_signin-hardening-ip', ['X-Forwarded-For' => '203.0.113.9'])
            ->assertSee('203.0.113.9');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get('/_signin-hardening-ip', ['X-Forwarded-For' => '203.0.113.9'])
            ->assertSee('198.51.100.7');
    });
});
