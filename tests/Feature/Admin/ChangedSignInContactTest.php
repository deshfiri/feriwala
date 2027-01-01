<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\ConfigureMobileVerificationRequirement;
use App\Domain\Account\Actions\SendMobileVerificationCode;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Notifications\SupplierVerifyEmail;
use App\Models\User;
use App\Notifications\Account\ContactVerifiedByStaff;
use App\Notifications\Account\VerifyEmailAddress;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Banij changing the email or mobile a partner or Vendor signs in with (D163):
 * the new one is verified, by its holder or by hand, before they go on.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

/** An active partner whose email and mobile are both verified. */
function changedContactPartner(?AccountStatus $status = null): BusinessAccount
{
    $account = testBusinessAccount($status);
    $account->owner->forceFill(['mobile' => '+8801712345678', 'email_verified_at' => now(), 'mobile_verified_at' => now()])->save();

    return $account->refresh();
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function partnerContactEdit(User $owner, array $changes): array
{
    return ['sections' => ['contact'], 'email' => $owner->email, 'mobile' => $owner->mobile, 'reason' => 'Asked by phone.', ...$changes];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function vendorContactEdit(Supplier $supplier, array $changes): array
{
    return [
        'contact_person_name' => $supplier->contact_person_name, 'email' => $supplier->email, 'mobile' => $supplier->mobile,
        'country_code' => 'BD', 'reason' => 'Asked by phone.', ...$changes,
    ];
}

describe('a partner', function () {
    it('gets a link at a changed email, and is held until it is opened', function (?AccountStatus $status) {
        $account = changedContactPartner($status);
        $owner = $account->owner;

        $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.profile', $account), partnerContactEdit($owner, ['email' => 'new@example.com']))
            ->assertSessionHasNoErrors();

        $owner->refresh();
        expect($owner->email)->toBe('new@example.com')
            ->and($owner->email_verified_at)->toBeNull()
            // Only what was changed has to be verified again.
            ->and($owner->mobile_verified_at)->not->toBeNull()
            ->and(ContactVerificationEvent::query()->where('event', 'contact_changed')->sole()->channel)->toBe('email');

        $audit = AuditLog::query()->where('action', 'account.details_updated_by_staff')->sole();
        expect($audit->before['email_verified'])->toBeTrue()->and($audit->after['email_verified'])->toBeFalse();

        $link = null;
        Notification::assertSentTo($owner, VerifyEmailAddress::class, function (VerifyEmailAddress $sent) use (&$link) {
            $link = $sent->link;

            return true;
        });
        Notification::assertNotSentTo($owner, ContactVerifiedByStaff::class);

        $this->actingAs($owner)->get(route('dashboard'))->assertRedirect();
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('step', 'email'));

        $this->get($link)->assertRedirect();
        expect($owner->refresh()->email_verified_at)->not->toBeNull();
    })->with(['active' => [null], 'being set up' => [AccountStatus::ApprovalPending]]);

    it('is asked for a code for a changed mobile, though the account is active', function () {
        $account = changedContactPartner();
        $owner = $account->owner;

        $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.profile', $account), partnerContactEdit($owner, ['mobile' => '01812345678', 'mobile_country' => 'BD']))
            ->assertSessionHasNoErrors();

        $owner->refresh();
        expect($owner->mobile)->toBe('+8801812345678')->and($owner->mobile_verified_at)->toBeNull();
        Notification::assertNothingSentTo($owner);

        $this->actingAs($owner)->get(route('dashboard'))->assertRedirect(route('verification.show'));
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('step', 'mobile'));
        // Support stays within reach.
        $this->get(route('support.index'))->assertOk();

        $code = app(VerificationCodes::class)->issue(SendMobileVerificationCode::PURPOSE, '+8801812345678');
        $this->post(route('verification.mobile.verify'), ['code' => $code])->assertRedirect();

        expect($owner->refresh()->mobile_verified_at)->not->toBeNull();
        $this->get(route('dashboard'))->assertOk();
    });

    it('is not held when Banij does not ask for mobiles, nor for one that was never verified', function () {
        $account = changedContactPartner();
        $owner = $account->owner;
        $owner->forceFill(['mobile_verified_at' => null])->save();

        $this->actingAs($owner)->get(route('dashboard'))->assertOk();

        $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.profile', $account), partnerContactEdit($owner, ['mobile' => '+8801812345678']))
            ->assertSessionHasNoErrors();
        app(ConfigureMobileVerificationRequirement::class)->handle($this->admin, false);

        $this->actingAs($owner->refresh())->get(route('dashboard'))->assertOk();
    });

    it('is verified by hand from the account page only, not in the edit', function () {
        $account = changedContactPartner();
        $owner = $account->owner;

        $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.profile', $account), partnerContactEdit($owner, [
                'email' => 'new@example.com', 'verify_email' => '1', 'mobile' => '+8801812345678',
            ]))
            ->assertSessionHasNoErrors();

        // A tick sent with the edit, as it once had, verifies nothing.
        expect($owner->refresh()->email_verified_at)->toBeNull()->and($owner->mobile_verified_at)->toBeNull();
        $this->get(route('admin.accounts.show', $account))->assertInertia(fn (Assert $page) => $page
            ->where('contact.email.contact', 'new@example.com')
            ->where('contact.email.verified', false)
            ->where('contact.mobile.contact', '+8801812345678')
            ->where('contact.mobile.verified', false)
            ->where('application.personal.email_verified', false)
            ->where('can.verify_email', true)
            ->where('can.verify_mobile', true));

        foreach (['email', 'mobile'] as $channel) {
            $this->post(route('admin.accounts.verify-contact', $account), ['channel' => $channel, 'reason' => 'Called them.'])->assertSessionHasNoErrors();
        }

        expect($owner->refresh()->email_verified_at)->not->toBeNull()->and($owner->mobile_verified_at)->not->toBeNull();
        $this->actingAs($owner)->get(route('dashboard'))->assertOk();
    });

    it('keeps its verification when neither is changed', function () {
        $account = changedContactPartner();
        $owner = $account->owner;

        $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.profile', $account), partnerContactEdit($owner, ['email' => mb_strtoupper($owner->email)]))
            ->assertSessionHasNoErrors();

        expect($owner->refresh()->email_verified_at)->not->toBeNull()->and($owner->mobile_verified_at)->not->toBeNull();
        Notification::assertNothingSentTo($owner);
    });
});

describe('a Vendor', function () {
    beforeEach(function () {
        $this->manager = testPlatformStaff(PlatformRole::SupplierManager);
        $this->supplier = Supplier::factory()->create(['business_type' => 'sole_proprietorship', 'country_code' => 'BD']);
        $this->supplier->forceFill(['email_verified_at' => now(), 'mobile_verified_at' => now()])->save();
    });

    it('gets a link at a changed email, and is held until it is opened', function () {
        $this->actingAs($this->manager)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, ['email' => 'New.Vendor@example.com']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('account.profile_edit.saved_link_sent'));

        $supplier = $this->supplier->refresh();
        expect($supplier->email)->toBe('new.vendor@example.com')
            ->and($supplier->email_verified_at)->toBeNull()
            ->and($supplier->mobile_verified_at)->not->toBeNull();

        $link = null;
        Notification::assertSentTo($supplier, SupplierVerifyEmail::class, function (SupplierVerifyEmail $sent) use (&$link, $supplier) {
            $link = $sent->toMail($supplier)->actionUrl;

            return true;
        });

        supplierTestSignIn($supplier);
        $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.verification.notice'));
        $this->get(route('supplier.verification.notice'))->assertOk();
        $this->get(route('supplier.support.index'))->assertOk();

        $this->get($link)->assertRedirect();
        expect($supplier->refresh()->email_verified_at)->not->toBeNull();
        Auth::guard('supplier')->setUser($supplier);
        $this->get(route('supplier.dashboard'))->assertOk();
    });

    it('is held for a changed mobile until staff verify it by hand', function () {
        $this->actingAs($this->manager)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, ['mobile' => '+8801912345678']))
            ->assertSessionHasNoErrors();

        $supplier = $this->supplier->refresh();
        expect($supplier->mobile_verified_at)->toBeNull();

        supplierTestSignIn($supplier);
        $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.verification.notice'));

        $this->actingAs($this->manager, 'web')->post(route('admin.suppliers.verify-contact', $supplier), ['channel' => 'mobile', 'reason' => 'Called the number.'])
            ->assertSessionHasNoErrors();

        Auth::guard('supplier')->setUser($supplier->refresh());
        $this->get(route('supplier.dashboard'))->assertOk();
    });

    it('is verified by hand from the Vendor page only, not in the edit', function () {
        $this->actingAs($this->manager)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, [
                'email' => 'new@example.com', 'verify_email' => '1', 'mobile' => '+8801912345678', 'verify_mobile' => '1',
            ]))
            ->assertSessionHasNoErrors();

        expect($this->supplier->refresh()->email_verified_at)->toBeNull()->and($this->supplier->mobile_verified_at)->toBeNull();

        foreach (['email', 'mobile'] as $channel) {
            $this->post(route('admin.suppliers.verify-contact', $this->supplier), ['channel' => $channel, 'reason' => 'Called them.'])->assertSessionHasNoErrors();
        }

        expect($this->supplier->refresh()->isVerified())->toBeTrue();
    });

    it('can be edited and verified by the Admin role, which still adds, approves and suspends none', function () {
        $this->actingAs($this->admin)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, ['email' => 'new@example.com', 'mobile' => '+8801912345678']))
            ->assertSessionHasNoErrors();

        expect($this->supplier->refresh()->email)->toBe('new@example.com')->and($this->supplier->isVerified())->toBeFalse();

        foreach (['email', 'mobile'] as $channel) {
            $this->post(route('admin.suppliers.verify-contact', $this->supplier), ['channel' => $channel, 'reason' => 'Called them.'])->assertSessionHasNoErrors();
        }

        expect($this->supplier->refresh()->isVerified())->toBeTrue()
            ->and($this->admin->can('supplier.create'))->toBeFalse()
            ->and($this->admin->can('supplier.approve'))->toBeFalse()
            ->and($this->admin->can('supplier.suspend'))->toBeFalse();
    });

    it('refuses another Vendor\'s email, and a change by staff who may not manage sign-ins', function () {
        $other = Supplier::factory()->create();

        $this->actingAs($this->manager)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, ['email' => $other->email]))
            ->assertSessionHasErrors('email');

        $editor = testPlatformStaff(PlatformRole::SeoManager);
        $editor->givePermissionTo('supplier.view', 'supplier.edit');

        $this->actingAs($editor)
            ->put(route('admin.suppliers.details.update', $this->supplier), vendorContactEdit($this->supplier, ['email' => 'new@example.com']))
            ->assertForbidden();

        expect($this->supplier->refresh()->isVerified())->toBeTrue();
    });
});
