<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\VerifyContactManually;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingProgress;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Package\Actions\AssignPackage;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * One onboarding, whichever panel moves it (D109).
 *
 * A step Banij completes is done for the partner too; a step not open yet is
 * shut by its address and its API, not only hidden; and the steps are read
 * from what happened rather than from a stored step.
 */

function onboardingSyncPackage(): Package
{
    return Package::create([
        'slug' => 'assigned-'.Str::lower(Str::random(8)),
        'name' => 'Growth',
        'fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
        'validity_days' => 365,
        'required_deposit' => Money::zero(),
        'minimum_balance' => Money::zero(),
        'is_active' => true,
        'is_public' => true,
    ]);
}

/** @return array<string, string> */
function onboardingSyncStates(BusinessAccount $account): array
{
    $progress = app(OnboardingProgress::class)->for($account->refresh());

    return collect($progress['steps'])->pluck('state', 'key')->all();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();

    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = testBusinessAccount(AccountStatus::PackageSelectionPending);
});

describe('a package Banij assigns', function () {
    it('skips choosing a package and keeps the payment due', function () {
        $package = onboardingSyncPackage();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => $package->slug,
                'payment' => 'due',
                'reason' => 'Chosen with the partner on a call.',
            ])
            ->assertSessionHasNoErrors();

        $subscription = UserPackage::query()->where('business_account_id', $this->account->id)->sole();

        expect($subscription->status)->toBe(UserPackageStatus::PendingPayment)
            ->and($subscription->source)->toBe(SubscriptionSource::Purchase)
            ->and($subscription->assigned_by)->toBe($this->superAdmin->id)
            ->and($this->account->refresh()->status)->toBe(AccountStatus::PaymentPending)
            ->and($this->account->activationPaymentIsWaived())->toBeFalse()
            ->and(onboardingSyncStates($this->account))->toMatchArray([
                'package' => 'done',
                'payment' => 'current',
                'kyc' => 'upcoming',
            ]);

        $owner = $this->account->owner;

        // Not asked again, by page or by form.
        $this->actingAs($owner)->get(route('packages.index'))->assertRedirect(route('checkout.show', absolute: false));
        $this->actingAs($owner)->post(route('packages.select', onboardingSyncPackage()->slug))->assertRedirect();

        expect(UserPackage::query()->where('business_account_id', $this->account->id)->sole()->is($subscription))->toBeTrue();

        $this->actingAs($owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'payment')
                ->where('progress.action.url', route('checkout.show', absolute: false))
                ->where('progress.package.name', 'Growth'));
    });

    it('skips the payment too when Banij waives it, and records who and why', function () {
        $package = onboardingSyncPackage();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => $package->slug,
                'payment' => 'waived',
                'reason' => 'Launch partner: no activation fee.',
            ])
            ->assertSessionHasNoErrors();

        $account = $this->account->refresh();

        expect($account->activationPaymentIsWaived())->toBeTrue()
            ->and($account->activation_payment_waived_by)->toBe($this->superAdmin->id)
            ->and($account->status)->toBe(AccountStatus::KycPending)
            // No payment is invented for money that never moved.
            ->and(Payment::query()->where('business_account_id', $account->id)->exists())->toBeFalse()
            ->and(UserPackage::query()->where('business_account_id', $account->id)->sole()->source)->toBe(SubscriptionSource::Manual)
            ->and(AuditLog::query()->where('action', 'package.assigned_for_onboarding')->sole()->reason)->toBe('Launch partner: no activation fee.')
            ->and(onboardingSyncStates($account))->toMatchArray([
                'package' => 'done',
                'payment' => 'done',
                'kyc' => 'current',
            ]);

        $this->actingAs($account->owner)->get(route('checkout.show'))->assertRedirect(route('kyc.create', absolute: false));
        $this->actingAs($account->owner)->get(route('kyc.create'))->assertOk();
    });

    it('lets only someone who decides activations waive the payment', function () {
        $packageManager = testPlatformStaff(PlatformRole::PackageManager);

        $this->actingAs($packageManager)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'waived',
                'reason' => 'Launch partner: no activation fee.',
            ])
            ->assertForbidden();

        expect($this->account->refresh()->activationPaymentIsWaived())->toBeFalse();
    });

    it('takes "paid" without a reason, as assigning needs none (owner, 2026-12-23)', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'paid',
                'reason' => '',
            ])
            ->assertSessionHasNoErrors();

        expect(onboardingSyncStates($this->account))->toMatchArray(['package' => 'done', 'payment' => 'done']);
    });

    it('asks why a payment is waived', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'waived',
                'reason' => '',
            ])
            ->assertSessionHasErrors('reason');

        expect($this->account->refresh()->activationPaymentIsWaived())->toBeFalse();
    });

    it('never swaps a package the partner has already paid for', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'due',
                'reason' => 'Moving them to Growth.',
            ])
            ->assertSessionHasErrors('package');

        expect(UserPackage::query()->where('business_account_id', $account->id)->sole()->status)
            ->toBe(UserPackageStatus::PendingPayment);
    });

    it('counts a package Banij gave for nothing as the package and the payment done', function () {
        // The way before D109: a live promotional term, nothing to pay, and
        // the partner was still being asked to choose and pay (owner, 2026-12-23).
        $account = testBusinessAccount(AccountStatus::PaymentPending);
        KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::Approved,
            'round' => 1,
        ]);
        app(AssignPackage::class)->handle(
            account: $account,
            package: onboardingSyncPackage(),
            actor: $this->superAdmin,
            reason: 'Launch partner.',
            startsAt: CarbonImmutable::now(),
            promotional: true,
        );

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.steps.2.state', 'done')
                ->where('progress.steps.3.state', 'done')
                ->where('progress.current_step', 'business')
                ->where('progress.package.body', __('onboarding.assigned.waived')));

        expect($account->refresh()->status)->toBe(AccountStatus::KycApproved)
            ->and(Payment::query()->where('business_account_id', $account->id)->exists())->toBeFalse();

        $this->actingAs($account->owner)->get(route('checkout.show'))->assertRedirect();
        $this->actingAs($account->owner)->get(route('packages.index'))->assertRedirect();

        // Banij can still change it: no money was received for it.
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'due',
                'reason' => 'Moving them to a paid package.',
            ])
            ->assertSessionHasNoErrors();
    });

    it('skips the payment when the partner already paid outside the platform, and says it was received', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'paid',
                'reason' => 'Paid in cash at the Dhaka office.',
            ])
            ->assertSessionHasNoErrors();

        $account = $this->account->refresh();
        $subscription = UserPackage::query()->where('business_account_id', $account->id)->sole();

        expect($subscription->source)->toBe(SubscriptionSource::Purchase)
            ->and($account->activationPaymentIsWaived())->toBeTrue()
            ->and(Payment::query()->where('business_account_id', $account->id)->exists())->toBeFalse()
            ->and(onboardingSyncStates($account))->toMatchArray(['package' => 'done', 'payment' => 'done', 'kyc' => 'current']);

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page->where('progress.package.body', __('onboarding.assigned.paid')));
    });

    it('shows a package Banij recorded as paid, or gave free, as that on the account page, not as awaiting payment', function (string $payment, string $label) {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => $payment,
                'reason' => 'Settled with Banij.',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.show', $this->account->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscription.status', 'pending_payment')
                ->where('subscription.status_label', $label)
                ->where('subscription.status_tone', 'success'));
    })->with([
        'paid outside' => ['paid', 'Paid outside the platform'],
        'free' => ['waived', 'Payment waived'],
    ]);

    it('asks for the payment again when Banij changes its mind from free to paid', function () {
        foreach (['waived', 'due'] as $payment) {
            $this->actingAs($this->superAdmin)
                ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                    'package' => onboardingSyncPackage()->slug,
                    'payment' => $payment,
                    'reason' => 'Changing the terms.',
                ])
                ->assertSessionHasNoErrors();
        }

        expect($this->account->refresh()->activationPaymentIsWaived())->toBeFalse()
            ->and(onboardingSyncStates($this->account))->toMatchArray(['package' => 'done', 'payment' => 'current']);
    });

    it('removes a package so another can be assigned, and the partner chooses again', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'waived',
                'reason' => 'Launch partner.',
            ]);

        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $this->account->public_id), ['reason' => 'Wrong package chosen.'])
            ->assertSessionHasNoErrors();

        $account = $this->account->refresh();

        expect(UserPackage::query()->where('business_account_id', $account->id)->sole()->status)->toBe(UserPackageStatus::Superseded)
            ->and($account->activationPaymentIsWaived())->toBeFalse()
            ->and($account->status)->toBe(AccountStatus::PackageSelectionPending)
            ->and(AuditLog::query()->where('action', 'package.removed_for_onboarding')->sole()->reason)->toBe('Wrong package chosen.')
            ->and(onboardingSyncStates($account))->toMatchArray(['package' => 'current', 'payment' => 'upcoming']);
    });

    it('never removes a package the partner paid for through Banij', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $account->public_id), ['reason' => 'Wrong package chosen.'])
            ->assertSessionHasErrors('reason');

        expect(UserPackage::query()->where('business_account_id', $account->id)->sole()->status)->toBe(UserPackageStatus::PendingPayment);
    });

    it('sends a partner waiting to pay back to choosing a package when Banij removes it', function () {
        $account = testBusinessAccount(AccountStatus::PaymentPending);
        testPendingPackageChoice($account, assignedBy: $this->superAdmin->id);

        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $account->public_id), ['reason' => 'Wrong package chosen.'])
            ->assertSessionHasNoErrors();

        expect($account->refresh()->status)->toBe(AccountStatus::PackageSelectionPending);
    });

    it('keeps a payment made outside Banij when its package is removed, and Banij chooses the next', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'paid',
                'reason' => 'Paid in cash at the office.',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $this->account->public_id), ['reason' => 'Wrong package chosen.'])
            ->assertSessionHasNoErrors();

        $account = $this->account->refresh();
        $requirements = app(ActivationRequirements::class);

        // The money stays: not asked to pay again, and the record of it unchanged.
        expect($account->activationPaidOutsidePlatform())->toBeTrue()
            ->and($account->activation_payment_waived_by)->toBe($this->superAdmin->id)
            ->and($account->activation_payment_waiver_reason)->toBe('Paid outside the platform: Paid in cash at the office.')
            ->and($requirements->activationPaid($account))->toBeTrue()
            ->and($requirements->awaitsPackageFromBanij($account))->toBeTrue()
            ->and($requirements->unmet($account))->toContain('No package is assigned yet.')
            ->and(AuditLog::query()->where('action', 'package.removed_for_onboarding')->sole()->after)
            ->toMatchArray(['paid_outside' => true]);

        // The partner waits for Banij's choice: nothing to choose, nothing to pay.
        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'package')
                ->where('progress.action', null)
                ->where('progress.package.heading', __('onboarding.assigned.choosing_heading')));

        $this->actingAs($account->owner)->post(route('packages.select', onboardingSyncPackage()->slug));

        expect(UserPackage::query()->where('business_account_id', $account->id)->where('status', UserPackageStatus::PendingPayment)->exists())->toBeFalse();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.show', $account->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('package_payment.kept', true)
                ->where('package_payment.paid_outside', true));
    });

    it('pays the next package Banij assigns with the payment kept, and never asks for it again', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => onboardingSyncPackage()->slug,
                'payment' => 'paid',
                'reason' => 'Paid in cash at the office.',
            ]);
        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $this->account->public_id), ['reason' => 'Wrong package chosen.']);

        $next = onboardingSyncPackage();

        // Not paid would charge the partner twice.
        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => $next->slug,
                'payment' => 'due',
                'reason' => 'The right package.',
            ])
            ->assertSessionHasErrors('package');

        $this->actingAs($this->superAdmin)
            ->post(route('admin.accounts.assign-package', $this->account->public_id), [
                'package' => $next->slug,
                'payment' => 'paid',
                'reason' => 'The right package.',
            ])
            ->assertSessionHasNoErrors();

        $account = $this->account->refresh();

        expect(UserPackage::query()->where('business_account_id', $account->id)->where('status', UserPackageStatus::PendingPayment)->sole()->package_id)->toBe($next->id)
            ->and($account->activation_payment_waiver_reason)->toBe('Paid outside the platform: Paid in cash at the office.')
            ->and(app(ActivationRequirements::class)->awaitsPackageFromBanij($account))->toBeFalse()
            ->and(app(ActivationRequirements::class)->unmet($account))->not->toContain('No package is assigned yet.')
            ->and(onboardingSyncStates($account))->toMatchArray(['package' => 'done', 'payment' => 'done']);
    });

    it('leaves an activated partner\'s package alone', function () {
        $active = testAccountWithPackageFeatures([], AccountStatus::Active);
        $term = UserPackage::query()->where('business_account_id', $active->id)->sole();
        $term->forceFill(['source' => SubscriptionSource::Promotional])->save();

        $this->actingAs($this->superAdmin)
            ->delete(route('admin.accounts.remove-package', $active->public_id), ['reason' => 'Wrong package chosen.'])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.show', $active->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.remove_package', false)->where('onboarding', null));

        expect($term->refresh()->status)->toBe(UserPackageStatus::Active)
            ->and($active->refresh()->status)->toBe(AccountStatus::Active)
            ->and(app(ActivationRequirements::class)->givenFreeByBanij($active))->toBeFalse();
    });

    it('shows the partner\'s steps on their admin page', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.show', $this->account->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->has('onboarding.steps', 8)
                ->where('onboarding.current_step', 'package'));
    });
});

describe('a step that is not open yet', function () {
    it('keeps identity verification shut until the package is paid for', function () {
        $owner = $this->account->owner;

        $this->actingAs($owner)->get(route('kyc.create'))->assertRedirect(route('packages.index', absolute: false));
        $this->actingAs($owner)->post(route('kyc.submit'))->assertRedirect();

        expect(KycSubmission::query()->where('business_account_id', $this->account->id)->exists())->toBeFalse();

        Sanctum::actingAs($owner);

        $this->getJson(route('mobile.v1.kyc.show'))
            ->assertForbidden()
            ->assertJson(['code' => 'onboarding_step_locked', 'step' => 'kyc', 'current_step' => 'package']);
    });

    it('opens identity verification once paid', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        $this->actingAs($account->owner)->get(route('kyc.create'))->assertOk();
    });

    it('does not let a partner swap a package they have paid for', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $paid = UserPackage::query()->where('business_account_id', $account->id)->sole();

        $this->actingAs($account->owner)->post(route('packages.select', onboardingSyncPackage()->slug))->assertRedirect();

        expect($paid->refresh()->status)->toBe(UserPackageStatus::PendingPayment)
            ->and(UserPackage::query()->where('business_account_id', $account->id)->count())->toBe(1);
    });

    it('does not take a second payment', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        $this->actingAs($account->owner)->post(route('checkout.pay'), ['gateway' => 'sslcommerz'])->assertRedirect();

        expect(Payment::query()->where('business_account_id', $account->id)->count())->toBe(1);
    });

    it('keeps the Learning Center for activated partners', function () {
        $this->actingAs($this->account->owner)->get(route('learning.index'))->assertRedirect(route('onboarding.status'));
    });
});

describe('records the stepper reads', function () {
    it('passes verification that Banij confirmed', function () {
        $account = testBusinessAccount(AccountStatus::Registered);
        $account->owner->forceFill(['email_verified_at' => null, 'mobile_verified_at' => null])->save();

        foreach ([VerifyContactManually::EMAIL, VerifyContactManually::MOBILE] as $channel) {
            app(VerifyContactManually::class)->handle($this->superAdmin, $account->owner->refresh(), $channel, 'Checked on a call.');
        }

        expect($account->refresh()->status)->toBe(AccountStatus::PackageSelectionPending)
            ->and(onboardingSyncStates($account))->toMatchArray(['verification' => 'done', 'package' => 'current']);
    });

    it('counts identity documents Banij sent, without counting them approved', function () {
        $account = testPaidOnboardingAccount(AccountStatus::PaymentPending);

        KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::Submitted,
            'round' => 1,
            'submitted_at' => now(),
        ]);

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'business')
                ->where('progress.steps.4.state', 'done'));

        expect($account->refresh()->status)->toBe(AccountStatus::KycSubmitted)
            ->and(app(ActivationRequirements::class)->kycApproved($account))->toBeFalse();
    });

    it('sends an account that reached identity unpaid back to its package, keeping its documents', function () {
        $account = testBusinessAccount(AccountStatus::KycPending);
        $draft = KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::Draft,
            'round' => 1,
        ]);

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page->where('progress.current_step', 'package'));

        expect($account->refresh()->status)->toBe(AccountStatus::PackageSelectionPending)
            ->and($draft->fresh())->not->toBeNull();
    });
});

describe('onboarding:reconcile', function () {
    it('writes nothing on a dry run, and is safe to apply twice', function () {
        $account = testBusinessAccount(AccountStatus::KycPending);
        $active = testBusinessAccount(AccountStatus::Active);

        $this->artisan('onboarding:reconcile')->assertSuccessful();

        expect($account->refresh()->status)->toBe(AccountStatus::KycPending);

        $this->artisan('onboarding:reconcile', ['--apply' => true])->assertSuccessful();

        expect($account->refresh()->status)->toBe(AccountStatus::PackageSelectionPending)
            ->and($active->refresh()->status)->toBe(AccountStatus::Active);

        $history = $account->statusHistory()->count();

        $this->artisan('onboarding:reconcile', ['--apply' => true])->assertSuccessful();

        expect($account->statusHistory()->count())->toBe($history);
    });
});
