<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Audit\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A partner keeps what the business is reached on, its address and the owner's
 * home up to date from their own profile (D165).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->owner = $this->account->owner;
});

it('shows the sign-in mobile and email until the business has its own', function () {
    $this->actingAs($this->owner)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('business.mobile', $this->owner->mobile)
            ->where('business.email', $this->owner->email)
            ->where('identity.mobile', $this->owner->mobile)
            ->has('business_edit.dialling_codes')
            ->where('home_address.lines', []));
});

it('lets the owner change the business mobile, email and address, on record', function () {
    $this->actingAs($this->owner)
        ->patch(route('profile.business.update'), [
            'business_mobile_country' => 'BD',
            'business_mobile' => '01811223344',
            'business_email' => 'Shop@Example.com',
            'business_place' => testVendorPlace('House 9, Road 2'),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $account = $this->account->refresh();

    expect($account->business_mobile)->toBe('+8801811223344')
        ->and($account->business_email)->toBe('shop@example.com')
        ->and(app(OnboardingApplication::class)->businessAddress($account)?->detailed_address)->toBe('House 9, Road 2')
        ->and($this->owner->refresh()->mobile)->not->toBe('+8801811223344');

    $audit = AuditLog::query()->where('action', 'account.business_contacts_updated')->sole();

    expect($audit->actor_id)->toBe($this->owner->id)
        ->and($audit->after['business_mobile'])->toBe('+8801811223344')
        ->and(AuditLog::query()->where('action', 'account.business_address_updated')->sole()->actor_id)->toBe($this->owner->id);
});

it('goes back to the sign-in ones when they are typed in again or emptied', function () {
    $this->account->forceFill(['business_mobile' => '+8801811223344', 'business_email' => 'shop@example.com'])->save();

    $this->actingAs($this->owner)
        ->patch(route('profile.business.update'), ['business_mobile' => $this->owner->mobile, 'business_email' => ''])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->business_mobile)->toBeNull()
        ->and($this->account->business_email)->toBeNull();
});

it('refuses a mobile that is not a number, and half an address, changing nothing', function () {
    $this->actingAs($this->owner)
        ->patch(route('profile.business.update'), ['business_mobile' => '123', 'business_email' => 'shop@example.com'])
        ->assertSessionHasErrors('business_mobile');
    $this->actingAs($this->owner)
        ->patch(route('profile.business.update'), ['business_email' => 'shop@example.com', 'business_place' => ['detailed_address' => 'House 9']])
        ->assertSessionHasErrors(['business_place.area_id' => __('address.banij.area_required')]);

    expect($this->account->refresh()->business_email)->toBeNull();
});

it('refuses a member who may not change the business, and a business still being set up', function () {
    $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();
    $new = testBusinessAccount(AccountStatus::ApprovalPending);

    $this->actingAs($manager)
        ->patch(route('profile.business.update'), ['business_email' => 'shop@example.com'])
        ->assertForbidden();
    $this->actingAs($new->owner)
        ->patch(route('profile.business.update'), ['business_email' => 'shop@example.com'])
        ->assertForbidden();

    $this->actingAs($manager)
        ->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('business_edit', null)->where('home_address', null));

    expect($this->account->refresh()->business_email)->toBeNull()
        ->and($new->refresh()->business_email)->toBeNull();
});

it('keeps the owner\'s home with their details, and only the owner\'s', function () {
    $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();
    $send = fn (User $user, string $home) => $this->actingAs($user)->patch(route('profile.update'), [
        'name' => $user->name,
        'email' => $user->email,
        'home_place' => testVendorPlace($home),
    ])->assertSessionHasNoErrors();

    $send($this->owner, 'Flat 3, Lake Road');
    $send($manager, 'Somebody else\'s home');

    expect(app(OnboardingApplication::class)->residentialAddress($this->account->refresh())?->detailed_address)->toBe('Flat 3, Lake Road')
        ->and(AuditLog::query()->where('action', 'account.home_address_updated')->sole()->actor_id)->toBe($this->owner->id);
});

it('records a change made on a staff visit as the administrator\'s', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);

    $this->actingAs($this->owner)
        ->withSession(['impersonation.admin_id' => $admin->id])
        ->patch(route('profile.business.update'), ['business_email' => 'shop@example.com'])
        ->assertSessionHasNoErrors();

    expect(AuditLog::query()->where('action', 'account.business_contacts_updated')->sole()->actor_id)->toBe($admin->id);
});
