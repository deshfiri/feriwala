<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\RequestApplicationCorrection;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Audit\Models\AuditLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Banij correcting a partner's application on their behalf (D117): through
 * the partner's own saves, to the same records, never a copy; with a reason,
 * audited as the staff member's; and what was asked of the partner is taken
 * off their list once Banij fixed it.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->account = testAccountReadyForActivation();
});

it('corrects the personal details on the same records, after the partner submitted, with the reason on record', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'Hasan Khan',
            'country' => 'BD',
            'nationality' => 'BD',
            'reason' => 'Spelled as on the passport.',
        ])
        ->assertSessionHasNoErrors();

    $owner = $this->account->owner->refresh();
    $account = $this->account->refresh();

    // The partner's own record, and the application stays submitted and at the gate.
    expect($owner->name)->toBe('Hasan Khan')
        ->and($account->hasSubmittedApplication())->toBeTrue()
        ->and($account->status)->toBe(AccountStatus::ApprovalPending);

    $audit = AuditLog::query()->where('action', 'onboarding.personal_details_saved_by_staff')->sole();

    expect($audit->actor_id)->toBe($this->staff->id)
        ->and($audit->reason)->toBe('Spelled as on the passport.')
        ->and($audit->after['legal_name'])->toBe('Hasan Khan');
});

it('demands a reason', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'Hasan Khan',
            'country' => 'BD',
            'nationality' => 'BD',
        ])
        ->assertSessionHasErrors('reason');
});

it('keeps one business address: the second edit changes the row the first one made', function () {
    $area = testBillingArea();
    $save = fn (string $line) => $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => 'ShopNex BD',
            'has_address' => true,
            'area_id' => $area->area_key,
            'detailed_address' => $line,
            'postcode' => '1209',
            'reason' => 'Address from the trade licence.',
        ])
        ->assertSessionHasNoErrors();

    $save('House 4, Road 7');
    $first = SharedAddress::query()->where('owner_id', $this->account->id)->sole();

    $save('House 9, Road 2');
    $second = SharedAddress::query()->where('owner_id', $this->account->id)->sole();

    expect($second->id)->toBe($first->id)
        ->and($second->detailed_address)->toBe('House 9, Road 2')
        ->and($this->account->refresh()->name)->toBe('ShopNex BD');
});

it('changes the domain, which clears the staff availability check made for the old one', function () {
    $this->account->forceFill([
        'preferred_domain_check_result' => 'unavailable',
        'preferred_domain_checked_at' => now(),
        'preferred_domain_checked_by' => $this->staff->id,
    ])->save();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.domain', $this->account), [
            'domain_name' => 'shopnex-bd',
            'domain_extension' => '.shop',
            'reason' => 'Partner agreed to this name by phone.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->preferredDomain())->toBe('shopnex-bd.shop')
        ->and($this->account->preferred_domain_check_result)->toBeNull();
});

it('takes what Banij fixed off the partner\'s list, and leaves the rest', function () {
    app(RequestApplicationCorrection::class)->handle(
        $this->account,
        $this->staff->id,
        ['legal_name' => 'Spelling', 'domain' => 'Taken'],
        'Two things wrong',
        'Please fix these.',
    );

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'Hasan Khan',
            'country' => 'BD',
            'nationality' => 'BD',
            'reason' => 'Fixed it for them.',
        ])
        ->assertSessionHasNoErrors();

    $account = $this->account->refresh();

    expect($account->correction_fields)->toBe(['domain' => 'Taken'])
        ->and($account->correction_sections)->toBe(['domain']);

    $this->actingAs($account->owner)
        ->get(route('onboarding.status'))
        ->assertInertia(fn (Assert $page) => $page->has('progress.corrections', 1)->where('progress.corrections.0.key', 'domain'));
});

it('is not open to someone without the right to edit accounts, nor to the account\'s own people', function () {
    $viewer = testPlatformStaff(PlatformRole::FinanceManager);

    $this->actingAs($viewer)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'X Y', 'country' => 'BD', 'nationality' => 'BD', 'reason' => 'x',
        ])
        ->assertForbidden();

    $this->actingAs($this->account->owner)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'X Y', 'country' => 'BD', 'nationality' => 'BD', 'reason' => 'x',
        ])
        ->assertForbidden();
});

it('shows the whole application on the account page, editable while it is being set up', function () {
    $this->actingAs($this->staff)
        ->get(route('admin.accounts.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('application.domain.address', 'ready-shop.shop')
            ->where('application_edit.domain.name', 'ready-shop')
            ->where('activation_payment', fn ($evidence) => is_string($evidence))
            ->where('activation_review_url', route('admin.activations.show', $this->account)));
});
