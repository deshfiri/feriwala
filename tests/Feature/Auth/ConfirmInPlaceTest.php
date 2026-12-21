<?php

use App\Domain\Access\Actions\ManageStaffChangeRequest;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

/**
 * D91: a password or passkey is asked for over the page somebody is on, and the
 * request that needed it is then sent again as it was. The browser's half is
 * tested in resources/js/lib/confirm-in-place.test.ts.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['inertia.ssr.enabled' => false]);
    $this->withoutVite();
});

/** @return array<string, string> what a Banij screen sends with every request */
function confirmInPlaceScreen(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Confirm-In-Place' => '1',
    ];
}

it('asks over the page on every kind of route that wants a password', function (string $method, string $route, array $parameters) {
    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin));
    $parameters = array_map(fn (string $value) => $value === 'somebody' ? User::factory()->create()->public_id : $value, $parameters);

    $this->call($method, route($route, $parameters), server: $this->transformHeadersToServerVars(confirmInPlaceScreen()))
        ->assertStatus(423)
        ->assertHeader('X-Confirm-In-Place', 'user')
        ->assertSessionMissing('url.intended');

    // One that cannot ask there is sent to the page that does.
    $this->call($method, route($route, $parameters))->assertRedirect(route('password.confirm'));
})->with([
    'money' => ['POST', 'admin.wallets.adjustments.store', ['wallet' => 'any']],
    'staff' => ['POST', 'admin.staff.suspend', ['user' => 'somebody']],
    'storage' => ['PATCH', 'admin.storage-settings.update', []],
    'a page' => ['GET', 'security.edit', []],
    "Fortify's own" => ['POST', 'two-factor.enable', []],
]);

it('lets the same request through once the password is confirmed', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('security.edit'), confirmInPlaceScreen())->assertStatus(423);

    $this->postJson(route('password.confirm.store'), ['password' => 'not-it'])->assertJsonValidationErrors('password');
    $this->get(route('security.edit'), confirmInPlaceScreen())->assertStatus(423);

    $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertCreated();
    expect($this->get(route('security.edit'), confirmInPlaceScreen())->status())->not->toBe(423);
});

it('keeps a shorter time limit of a route', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->withSession(['auth.password_confirmed_at' => time() - 600]);

    $request = app(ManageStaffChangeRequest::class)->request(testPlatformStaff(PlatformRole::SuperAdmin), auth()->user(), StaffChange::Suspend, 'Leaving the company this week.');

    // Ten minutes ago is enough for most, not for approving a change to a Super Admin.
    $this->post(route('admin.staff.requests.approve', $request->public_id), [], confirmInPlaceScreen())->assertStatus(423);
    $this->post(route('admin.permissions.store'), [], confirmInPlaceScreen())->assertSessionHasErrors('name');
});

it('asks a Vendor for their own password', function () {
    $supplier = Supplier::factory()->create();
    $this->actingAs($supplier, 'supplier')->withSession(['auth.password_confirmed_at' => time()]);

    $this->get(route('supplier.security.edit'), confirmInPlaceScreen())
        ->assertStatus(423)
        ->assertHeader('X-Confirm-In-Place', 'supplier');

    $this->postJson(route('supplier.password.confirm.store'), ['password' => 'not-it'])->assertJsonValidationErrors('password');
    $this->postJson(route('supplier.password.confirm.store'), ['password' => 'password'])->assertCreated();

    expect($this->get(route('supplier.security.edit'), confirmInPlaceScreen())->status())->not->toBe(423);
});

it('brings somebody whose session ran out back to the page they were on', function () {
    Route::middleware('web')->post('_test/session-over', fn () => throw new TokenMismatchException);
    $page = route('profile.edit');

    $this->post('_test/session-over', [], ['X-Inertia' => 'true', 'Referer' => $page])
        ->assertStatus(419)
        ->assertSessionHas('url.intended', $page);

    $this->post('_test/session-over', [], ['X-Inertia' => 'true', 'Referer' => 'https://elsewhere.example/page'])->assertStatus(419);
    expect(session('url.intended'))->toBe($page);
});
