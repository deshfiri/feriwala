<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The partner page's one "Edit details" pop-up (D128): every part saved in one
 * go, with one reason, through the actions that already own each part; only
 * the parts that changed are touched.
 */

/**
 * What the pop-up posts: every field as it stands, plus the parts that changed.
 *
 * @param  list<string>  $sections
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function accountProfileEdit(BusinessAccount $account, array $sections, array $changes = []): array
{
    $owner = $account->owner;

    return [
        'legal_name' => $owner->name,
        'country' => $owner->country ?? 'BD',
        'email' => $owner->email,
        'mobile' => $owner->mobile,
        'business_name' => $account->name,
        'reason' => 'Corrected from the trade licence.',
        ...$changes,
        'sections' => $sections,
    ];
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::Admin);
});

it('saves the changed parts of an active partner in one go, each on its own record', function () {
    $account = testBusinessAccount();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, ['personal', 'business'], [
            'legal_name' => 'Hasan Khan',
            'business_name' => 'Hasan Traders',
        ]))
        ->assertSessionHasNoErrors();

    expect($account->owner->refresh()->name)->toBe('Hasan Khan')
        ->and($account->refresh()->name)->toBe('Hasan Traders');

    $audit = AuditLog::query()->where('action', 'account.details_updated_by_staff')->sole();

    expect($audit->actor_id)->toBe($this->staff->id)
        ->and($audit->reason)->toBe('Corrected from the trade licence.');
});

it('leaves a part that was not changed alone, even when its fields are sent', function () {
    $account = testBusinessAccount();
    $name = $account->name;

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, ['personal'], [
            'legal_name' => 'Hasan Khan',
            'business_name' => 'Not meant to land',
        ]))
        ->assertSessionHasNoErrors();

    expect($account->refresh()->name)->toBe($name);
});

it('needs a reason, and a part that was changed', function () {
    $account = testBusinessAccount();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), [...accountProfileEdit($account, ['personal']), 'reason' => ''])
        ->assertSessionHasErrors('reason');

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, []))
        ->assertSessionHasErrors('sections');
});

it('changes the preferred domain only while the account is being set up', function () {
    $account = testBusinessAccount();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, ['domain'], [
            'domain_name' => 'hasantraders',
            'domain_extension' => '.com',
        ]))
        ->assertSessionHasErrors('sections.0');
});

it('sets a business mobile of its own for a partner being set up, through the application save', function () {
    $account = testAccountReadyForActivation();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, ['business'], [
            'use_personal_mobile' => '0',
            'business_mobile' => '01712345678',
            'business_mobile_country' => 'BD',
            'use_personal_email' => '1',
            'has_address' => '0',
            'domain_name' => (string) $account->preferred_domain_name,
            'domain_extension' => (string) $account->preferred_domain_extension,
        ]))
        ->assertSessionHasNoErrors();

    expect($account->refresh()->business_mobile)->toBe('+8801712345678')
        ->and($account->business_mobile_verified_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'onboarding.business_setup_saved_by_staff')->exists())->toBeTrue();
});

it('is refused to someone who may not edit, and sends the pop-up only to someone who may', function () {
    $account = testBusinessAccount();
    $viewer = testPlatformStaff(PlatformRole::ContentManager);

    $this->actingAs($viewer)
        ->put(route('admin.accounts.details.profile', $account), accountProfileEdit($account, ['personal']))
        ->assertForbidden();

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.show', $account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('profile_edit.values.legal_name', $account->owner->name)
            ->where('profile_edit.onboarding', false));
});
