<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\RequestApplicationCorrection;
use App\Domain\Account\ApplicationFields;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Banij correcting a partner's application on their behalf (D117), every
 * field of it (D120): through
 * the partner's own saves, to the same records, never a copy; with a reason,
 * audited as the staff member's; and what was asked of the partner is taken
 * off their list once Banij fixed it.
 */

/**
 * The sign-in mobile and email as they stand, which the personal details edit
 * always sends (D120).
 *
 * @return array{email: string, mobile: string}
 */
function applicationEditSignIn(BusinessAccount $account): array
{
    return ['email' => (string) $account->owner->email, 'mobile' => (string) $account->owner->mobile];
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->account = testAccountReadyForActivation();
});

it('corrects the personal details on the same records, after the partner submitted, with the reason on record', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account),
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

it('keeps the nationality as the partner gave it, since Banij\'s edit does not ask it', function () {
    $this->account->owner->forceFill(['nationality' => 'IN'])->save();

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account),
            'legal_name' => 'Hasan Khan',
            'country' => 'BD',
            'reason' => 'Spelled as on the passport.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->owner->refresh()->nationality)->toBe('IN')
        ->and($this->account->owner->name)->toBe('Hasan Khan');
});

it('demands a reason', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account),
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
            'use_personal_mobile' => true,
            'use_personal_email' => true,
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
        ['business_name' => 'Spelling', 'domain' => 'Taken'],
        'Two things wrong',
        'Please fix these.',
    );

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => 'ShopNex Bangladesh',
            'use_personal_mobile' => true,
            'use_personal_email' => true,
            'has_address' => false,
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

it('clears an old request to fix the name or country, which has no partner page any more (D121)', function () {
    $this->account->forceFill([
        'correction_sections' => ['personal', 'domain'],
        'correction_fields' => ['legal_name' => 'Spelling', 'country' => null, 'domain' => 'Taken'],
    ])->save();
    $other = testAccountReadyForActivation();
    $other->forceFill(['correction_sections' => ['personal'], 'correction_fields' => ['nationality' => null]])->save();

    (require database_path('migrations/2027_03_09_100000_clear_personal_details_corrections.php'))->up();

    expect($this->account->refresh()->correction_sections)->toBe(['domain'])
        ->and($this->account->correction_fields)->toBe(['domain' => 'Taken'])
        ->and($other->refresh()->correction_sections)->toBeNull()
        ->and($other->correction_fields)->toBeNull();
});

it('sets a business mobile and email for the partner with no code, proved by Banij on record', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => $this->account->name,
            'use_personal_mobile' => false,
            'mobile_country' => 'BD',
            'mobile' => '01812345678',
            'use_personal_email' => false,
            'email' => 'Sales@ShopNex.test',
            'has_address' => false,
            'reason' => 'Partner gave these by phone.',
        ])
        ->assertSessionHasNoErrors();

    $account = $this->account->refresh();

    expect($account->business_mobile)->toBe('+8801812345678')
        ->and($account->business_mobile_verified_at)->not->toBeNull()
        ->and($account->business_email)->toBe('sales@shopnex.test')
        ->and($account->business_email_verified_at)->not->toBeNull();

    // What changed and why, never the number or address themselves.
    $audit = AuditLog::query()->where('action', 'onboarding.business_setup_saved_by_staff')->sole();
    expect($audit->after['changed'])->toBe(['business_mobile', 'business_email'])
        ->and($audit->reason)->toBe('Partner gave these by phone.')
        ->and(json_encode($audit->after))->not->toContain('1812345678')
        ->and(json_encode($audit->after))->not->toContain('shopnex.test');

    // Back to the sign-in ones: the business's own are gone.
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => $this->account->name,
            'use_personal_mobile' => true,
            'use_personal_email' => true,
            'has_address' => false,
            'reason' => 'Partner asked to use their own.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->business_mobile)->toBeNull()
        ->and($this->account->business_email)->toBeNull()
        ->and($this->account->business_mobile_verified_at)->toBeNull();
});

it('refuses a business mobile that is not a mobile number', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => $this->account->name,
            'use_personal_mobile' => false,
            'mobile_country' => 'BD',
            'mobile' => '12',
            'use_personal_email' => true,
            'has_address' => false,
            'reason' => 'Typo test.',
        ])
        ->assertSessionHasErrors(['mobile' => __('onboarding.refused.mobile_invalid')]);

    expect($this->account->refresh()->business_mobile)->toBeNull();
});

it('changes the sign-in mobile and email through the account\'s own edit, unique as ever', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => $this->account->owner->name,
            'country' => 'BD',
            'nationality' => 'BD',
            'mobile_country' => 'BD',
            'mobile' => '01912345678',
            'email' => 'new-owner@example.test',
            'reason' => 'Partner lost the old SIM.',
        ])
        ->assertSessionHasNoErrors();

    $owner = $this->account->owner->refresh();
    expect($owner->mobile)->toBe('+8801912345678')
        ->and($owner->email)->toBe('new-owner@example.test');
    expect(AuditLog::query()->where('action', 'account.details_updated_by_staff')->sole()->after)
        ->toHaveKeys(['email', 'mobile']);

    // Someone else's email: refused, and nothing of the edit is kept.
    $other = User::factory()->create(['email' => 'taken@example.test']);
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'legal_name' => 'Somebody Else',
            'country' => 'BD',
            'nationality' => 'BD',
            'mobile' => (string) $owner->mobile,
            'email' => $other->email,
            'reason' => 'Wrong one.',
        ])
        ->assertSessionHasErrors('email');

    expect($owner->refresh()->email)->toBe('new-owner@example.test')
        ->and($owner->name)->not->toBe('Somebody Else');
});

it('takes off the partner\'s list only what Banij changed, not the rest of the card', function () {
    app(RequestApplicationCorrection::class)->handle(
        $this->account,
        $this->staff->id,
        ['business_name' => 'Use the shop sign', 'business_email' => 'Bounces', 'domain' => 'Taken'],
        'Three things wrong',
        'Please fix these.',
    );

    // The name is fixed by Banij; the email and the domain are still asked of the partner.
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => 'ShopNex Bazar',
            'use_personal_mobile' => true,
            'use_personal_email' => true,
            'has_address' => false,
            'reason' => 'Name from the shop sign.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->correction_fields)->toEqual(['business_email' => 'Bounces', 'domain' => 'Taken'])
        ->and($this->account->correction_sections)->toBe(['business', 'domain'])
        ->and($this->account->business_setup_completed_at)->toBeNull();

    // The partner is still taken to the business page for what is left.
    $this->actingAs($this->account->owner)
        ->get(route('onboarding.status'))
        ->assertInertia(fn (Assert $page) => $page->where('progress.current_step', 'business'));

    // Saving the domain as it is changes nothing, so it is still asked.
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.domain', $this->account), [
            'domain_name' => 'ready-shop', 'domain_extension' => '.shop', 'reason' => 'Looked at it.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->correction_fields)->toEqual(['business_email' => 'Bounces', 'domain' => 'Taken']);

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.domain', $this->account), [
            'domain_name' => 'shopnex-bazar', 'domain_extension' => '.com', 'reason' => 'Partner chose this by phone.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->correction_fields)->toBe(['business_email' => 'Bounces'])
        ->and($this->account->correction_sections)->toBe(['business']);
});

it('leaves an account without a business address without one when Banij edits the name', function () {
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.business', $this->account), [
            'name' => 'ShopNex BD',
            'use_personal_mobile' => true,
            'use_personal_email' => true,
            'has_address' => false,
            'reason' => 'Name only.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->account->refresh()->name)->toBe('ShopNex BD')
        ->and(SharedAddress::query()->where('owner_id', $this->account->id)->exists())->toBeFalse();
});

it('corrects which country issued the identity document on the approved round, with what it was on record', function () {
    $round = KycSubmission::query()->where('business_account_id', $this->account->id)->sole();
    $round->forceFill(['issuing_country' => 'BD'])->save();

    $this->actingAs($this->staff)
        ->get(route('admin.activations.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page->where('edit.personal.issuing_country', 'BD'));

    $edit = fn (string $country) => $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account),
            'legal_name' => (string) $this->account->owner->name,
            'country' => 'BD',
            'nationality' => 'BD',
            'issuing_country' => $country,
            'reason' => 'The passport is Indian.',
        ]);

    $edit('ZZ')->assertSessionHasErrors('issuing_country');
    expect($round->refresh()->issuing_country)->toBe('BD');

    $edit('IN')->assertSessionHasNoErrors();

    // The approval stands: only the description of the document changed.
    expect($round->refresh()->issuing_country)->toBe('IN')
        ->and($round->status)->toBe(KycStatus::Approved)
        ->and($this->account->refresh()->status)->toBe(AccountStatus::ApprovalPending);

    $audit = AuditLog::query()->where('action', 'kyc.issuing_country_corrected')->sole();
    expect($audit->before)->toBe(['issuing_country' => 'BD'])
        ->and($audit->after)->toBe(['issuing_country' => 'IN'])
        ->and($audit->reason)->toBe('The passport is Indian.');
});

it('offers every application field the partner is asked for sending back, named in both languages, with reasons that exist', function () {
    // A field added to ApplicationFields is sent back the same way as the rest (D120).
    $ts = (string) file_get_contents(resource_path('js/lib/reasons.ts'));

    $this->actingAs($this->staff)
        ->get(route('admin.activations.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page->has('send_back.fields', count(ApplicationFields::askable())));

    // No longer asked of the partner, so not sent back to them (D150).
    expect(array_column(ApplicationFields::options(), 'key'))->not->toContain('domain');

    foreach (ApplicationFields::options() as $field) {
        foreach (['en', 'bn'] as $locale) {
            expect(trans('onboarding.correction.fields.'.$field['key'], [], $locale))
                ->not->toBe('onboarding.correction.fields.'.$field['key'], "{$locale}: {$field['key']} has no label");
        }

        expect($ts)->toContain("    {$field['reasons']}: [\n");
    }

    expect($ts)->toContain('    '.ApplicationFields::GENERAL_REASONS.": [\n");
});

it('verifies a sign-in mobile or email Banij changes, or vouches for, with no code, recorded as verified by hand', function () {
    $owner = $this->account->owner;
    $owner->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($this->staff)
        ->get(route('admin.activations.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('edit.personal.email_verified', false)
            ->where('edit.personal.can_verify_email', true));

    // Vouched for as it is.
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account),
            'legal_name' => (string) $owner->name,
            'country' => 'BD',
            'nationality' => 'BD',
            'verify_email' => true,
            'reason' => 'Partner confirmed it on a call.',
        ])
        ->assertSessionHasNoErrors();

    expect($owner->refresh()->email_verified_at)->not->toBeNull();
    expect(AuditLog::query()->where('action', 'identity.email_verified_by_staff')->sole()->reason)->toBe('Partner confirmed it on a call.');

    // Changed while unverified: verified with no code, the same way.
    $owner->forceFill(['mobile_verified_at' => null])->save();
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.application.personal', $this->account), [
            'email' => (string) $owner->email,
            'mobile_country' => 'BD',
            'mobile' => '01712340000',
            'legal_name' => (string) $owner->name,
            'country' => 'BD',
            'nationality' => 'BD',
            'reason' => 'New SIM.',
        ])
        ->assertSessionHasNoErrors();

    expect($owner->refresh()->mobile)->toBe('+8801712340000')
        ->and($owner->mobile_verified_at)->not->toBeNull();
    expect(AuditLog::query()->where('action', 'identity.mobile_verified_by_staff')->sole()->reason)->toBe('New SIM.');
});

it('is not open to someone without the right to edit accounts, nor to the account\'s own people', function () {
    $viewer = testPlatformStaff(PlatformRole::FinanceManager);

    $this->actingAs($viewer)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account), 'legal_name' => 'X Y', 'country' => 'BD', 'nationality' => 'BD', 'reason' => 'x',
        ])
        ->assertForbidden();

    $this->actingAs($this->account->owner)
        ->put(route('admin.accounts.application.personal', $this->account), [
            ...applicationEditSignIn($this->account), 'legal_name' => 'X Y', 'country' => 'BD', 'nationality' => 'BD', 'reason' => 'x',
        ])
        ->assertForbidden();
});

it('shows the whole application on the account page, editable while it is being set up', function () {
    $this->actingAs($this->staff)
        ->get(route('admin.accounts.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('application.domain.address', 'ready-shop.shop')
            ->where('application_edit.domain.name', 'ready-shop')
            ->where('application_edit.personal.email', $this->account->owner->email)
            ->has('application_edit.dialling_codes')
            ->where('activation_payment', fn ($evidence) => is_string($evidence))
            ->where('activation_review_url', route('admin.activations.show', $this->account)));
});
