<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\ErrorReport;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Support\Errors\ErrorKind;
use App\Support\Errors\RestrictedAccess;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Whatever goes wrong, the person is told what happened, why, what to do and
 * — for a fault on our side — a reference to quote: as a pop-up over the
 * screen they were on, or a full Banij page when opened directly. Nothing
 * technical ever reaches them; it goes to the error report instead.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['app.debug' => false]);

    Route::middleware('web')->group(function () {
        Route::get('/__errors/boom', fn () => throw new RuntimeException('SQLSTATE[42P01]: relation "secret_table" does not exist'));
        Route::post('/__errors/boom', fn () => throw new RuntimeException('SQLSTATE[42P01]: secret'));
        Route::post('/__errors/forbidden', fn () => abort(403, 'Only the account owner can close the shop.'));
        Route::post('/__errors/bare-forbidden', fn () => abort(403));
        Route::post('/__errors/missing', fn () => throw (new ModelNotFoundException)->setModel(User::class, [42]));
        Route::post('/__errors/wallet', fn () => throw WalletOperationRefused::insufficientBalance(Money::fromDecimal('500.00'), Money::fromDecimal('120.00')));
        Route::post('/__errors/expired-session', fn () => throw new TokenMismatchException);
        Route::post('/__errors/restricted', fn () => throw RestrictedAccess::because(ErrorKind::Kyc));
        Route::get('/api/__errors/boom', fn () => throw new RuntimeException('secret'));
    });
});

/** The headers a Banij screen sends with each request. */
function friendlyInertia(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];
}

it('explains a server fault in the pop-up, with a reference, and keeps the details out of sight', function () {
    $partner = testBusinessAccount()->owner;

    $response = $this->actingAs($partner)->withHeaders(friendlyInertia())->post('/__errors/boom');

    $response->assertStatus(500)->assertJsonPath('banijError.kind', 'server');

    $error = $response->json('banijError');
    expect($error['title'])->toBe('Something went wrong')
        ->and($error['reference'])->toMatch('/^ERR-[A-Z0-9]{4}-[A-Z0-9]{4}$/')
        ->and($error['retry'])->toBeTrue()
        ->and($error['action']['key'])->toBe('retry')
        ->and($error['support']['href'])->toBe(route('support.create'))
        ->and($response->headers->get('X-Error-Reference'))->toBe($error['reference'])
        ->and($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->getContent())->not->toContain('secret');

    // What happened is kept, under the same reference, for Admin → Error reports.
    $report = ErrorReport::query()->where('reference', $error['reference'])->firstOrFail();
    expect($report->status)->toBe(500)
        ->and($report->exception)->toBe(RuntimeException::class)
        ->and($report->message)->toContain('SQLSTATE[42P01]: secret')
        ->and($report->user_id)->toBe($partner->id)
        ->and($report->method)->toBe('POST');
});

it('shows a full Banij error page when the address is opened directly', function () {
    $response = $this->get('/__errors/boom');

    $response->assertStatus(500)
        ->assertSee('Something went wrong')
        // The number as a tag, what to do in a line of its own (owner, 2026-12-22).
        ->assertSee('Error 500')
        ->assertSee(__('errors.kinds.server.solution'))
        ->assertDontSee('What you can do')
        ->assertSee('ERR-', false)
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('secret_table');

    // The error's number is the page's picture: no logo (owner, 2026-12-22).
    expect($response->getContent())->not->toContain('data:image/png;base64,')
        ->and($response->getContent())->toMatch('/class="number server"[^>]*>500</');
});

it('offers Go back only to the page this one was opened from on this site, and never keeps the page (owner, 2026-12-22)', function () {
    // The browser's own history stepped back into the same refusal, or into a
    // kept copy of the maintenance page.
    $this->get('/__errors/boom')
        ->assertDontSee(__('errors.labels.back'));

    $fromAPage = $this->withHeader('Referer', url('/admin/accounts'))->get('/__missing-page');
    $fromAPage->assertNotFound()
        ->assertSee('href="'.url('/admin/accounts').'"', false)
        ->assertSee(__('errors.labels.back'));
    expect($fromAPage->headers->get('Cache-Control'))->toContain('no-store')
        ->and($fromAPage->getContent())->not->toContain('history.back');

    $this->withHeader('Referer', 'https://elsewhere.example/page')->get('/__missing-page')
        ->assertDontSee('elsewhere.example');
});

it('passes on a refusal written for the reader, and words a bare one itself', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)->withHeaders(friendlyInertia())->post('/__errors/forbidden')
        ->assertStatus(403)
        ->assertJsonPath('banijError.kind', 'permission')
        ->assertJsonPath('banijError.reason', 'Only the account owner can close the shop.')
        ->assertJsonPath('banijError.action.href', route('dashboard'))
        ->assertJsonPath('banijError.reference', null);

    $this->actingAs($partner)->withHeaders(friendlyInertia())->post('/__errors/bare-forbidden')
        ->assertJsonPath('banijError.title', 'You don\'t have access')
        ->assertJsonPath('banijError.reason', 'Your role does not include permission for this page or action.');

    // Nothing for a 4xx is written to the error report.
    expect(ErrorReport::query()->count())->toBe(0);
});

it('never repeats what a missing record says about the database', function () {
    $this->actingAs(testBusinessAccount()->owner)->withHeaders(friendlyInertia())->post('/__errors/missing')
        ->assertStatus(404)
        ->assertJsonPath('banijError.kind', 'not_found')
        ->assertJsonPath('banijError.title', 'Page not found')
        ->assertDontSee('No query results')
        ->assertDontSee('App\\\\Models');
});

it('turns a business rule refusing into its own explanation and button', function () {
    $this->actingAs(testBusinessAccount()->owner)->withHeaders(friendlyInertia())->post('/__errors/wallet')
        ->assertStatus(422)
        ->assertJsonPath('banijError.kind', 'insufficient_balance')
        ->assertJsonPath('banijError.title', 'Not enough balance')
        ->assertJsonPath('banijError.action.key', 'add_balance')
        ->assertJsonPath('banijError.action.href', route('wallet.top-up.create'));

    $this->actingAs(testBusinessAccount()->owner)->withHeaders(friendlyInertia())->post('/__errors/restricted')
        ->assertStatus(403)
        ->assertJsonPath('banijError.kind', 'kyc')
        ->assertJsonPath('banijError.action.label', 'Verify Account')
        ->assertJsonPath('banijError.action.href', route('kyc.create'));

    // Refusals are explained, not filed as faults.
    expect(ErrorReport::query()->where('exception', RestrictedAccess::class)->exists())->toBeFalse();
});

it('offers to refresh when the session has expired', function () {
    $this->actingAs(testBusinessAccount()->owner)->withHeaders(friendlyInertia())->post('/__errors/expired-session')
        ->assertStatus(419)
        ->assertJsonPath('banijError.kind', 'session_expired')
        ->assertJsonPath('banijError.action.key', 'reload');
});

it('tells a partner whose package lacks a feature to upgrade, and one whose package ran out to renew', function () {
    $without = testAccountWithPackageFeatures([PackageFeature::OrderLimit->value => 10]);

    // A page shows the package block in its place (D136); an action behind it
    // is refused with the pop-up.
    $this->actingAs($without->owner)->withHeaders(friendlyInertia())
        ->post(route('staff.invitations.store'), ['email' => 'someone@example.com', 'role' => 'staff'])
        ->assertStatus(403)
        ->assertJsonPath('banijError.kind', 'package_feature')
        ->assertJsonPath('banijError.action.label', 'Upgrade Package')
        ->assertJsonPath('banijError.action.href', route('subscription.change.index'));

    $expired = testAccountWithPackageFeatures([PackageFeature::StaffLimit->value => 5]);
    $expired->currentPackage->forceFill(['expires_at' => now()->subMonth(), 'grace_ends_at' => now()->subWeek()])->save();

    $this->actingAs($expired->fresh()->owner)->withHeaders(friendlyInertia())->get(route('staff.index'))
        ->assertStatus(403)
        ->assertJsonPath('banijError.kind', 'package_expired')
        ->assertJsonPath('banijError.title', 'Your package has expired')
        ->assertJsonPath('banijError.action.href', route('subscription.renew.show'));
});

it('answers in the person\'s language', function () {
    $partner = testBusinessAccount()->owner;
    $partner->forceFill(['locale' => 'bn'])->save();

    $this->actingAs($partner)->withHeaders(friendlyInertia())->post('/__errors/bare-forbidden')
        ->assertJsonPath('banijError.title', 'আপনার প্রবেশাধিকার নেই')
        ->assertJsonPath('banijError.labels.close', 'বন্ধ করুন');
});

it('leaves API callers their JSON, adding only the reference', function () {
    $response = $this->getJson('/api/__errors/boom');

    $response->assertStatus(500)->assertJsonMissingPath('banijError');
    expect($response->headers->get('X-Error-Reference'))->toMatch('/^ERR-/');
});

it('lets staff who read the activity log look an error up by its reference, and nobody else', function () {
    $error = $this->actingAs(testBusinessAccount()->owner)->withHeaders(friendlyInertia())->post('/__errors/boom')->json('banijError');

    $admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->flushHeaders()->actingAs($admin)
        ->get(route('admin.error-reports.index', ['search' => $error['reference']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/error-reports/index')
            ->has('reports.data', 1)
            ->where('reports.data.0.reference', $error['reference'])
            ->where('reports.data.0.status', 500));

    // As read out over the phone: small letters, no dashes.
    $this->actingAs($admin)
        ->get(route('admin.error-reports.index', ['search' => strtolower(str_replace('-', '', $error['reference']))]))
        ->assertInertia(fn (Assert $page) => $page->has('reports.data', 1)->where('reports.data.0.reference', $error['reference']));

    $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->get(route('admin.error-reports.index'))->assertForbidden();
    $this->actingAs(testBusinessAccount()->owner)->get(route('admin.error-reports.index'))->assertForbidden();
});
