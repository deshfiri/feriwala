<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\AdvanceAccountPastVerification;
use App\Domain\Account\Actions\RequestApplicationCorrection;
use App\Domain\Account\Actions\SavePersonalDetails;
use App\Domain\Account\ApplicationFields;
use App\Domain\Account\Data\PersonalDetails;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Actions\ReviewKyc;
use App\Domain\Kyc\Data\KycDecision;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use App\Notifications\Account\ApplicationCorrectionRequested;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Finder\SplFileInfo;

/*
 * Partner onboarding v2 (D39): pay first, then identity, personal details and
 * business setup, then an application a person reviews — and nothing activates
 * on its own.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** An owner whose package is paid for and whose KYC documents are in. */
function onboardingApplicant(AccountStatus $status = AccountStatus::KycSubmitted): BusinessAccount
{
    $account = testBusinessAccount($status);
    $account->owner->forceFill(['mobile' => '+8801711111111', 'mobile_verified_at' => now(), 'email_verified_at' => now()])->save();

    Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'amount' => Money::fromDecimal('6000.00'),
        'currency_code' => 'BDT',
        'completed_at' => now(),
    ]);

    KycSubmission::create(['business_account_id' => $account->id, 'status' => KycStatus::Submitted, 'round' => 1]);

    return $account->refresh();
}

/**
 * @return array<string, mixed>
 */
function onboardingDetailsPayload(array $chain, array $overrides = []): array
{
    return [
        'legal_name' => 'Ayesha Rahman',
        'mobile_country' => 'BD',
        'mobile_number' => '01711111111',
        'country' => 'BD',
        'nationality' => 'BD',
        'date_of_birth' => '1992-04-12',
        'division_id' => $chain['division']->id,
        'district_id' => $chain['district']->id,
        'upazila_id' => $chain['upazila']->id,
        'union_id' => $chain['union']->id,
        'detailed_address' => 'House 4, Road 2, Block B',
        'postcode' => '1216',
        ...$overrides,
    ];
}

/**
 * @return array<string, mixed>
 */
function onboardingBusinessPayload(array $overrides = []): array
{
    return [
        'name' => 'Ayesha Fashion House',
        'domain_name' => 'ayesha-fashion',
        'domain_extension' => '.shop',
        'use_personal_mobile' => true,
        'use_personal_email' => true,
        'has_address' => false,
        ...$overrides,
    ];
}

function onboardingCompleteApplication(BusinessAccount $account): void
{
    $account->forceFill([
        'personal_details_completed_at' => now(),
        'business_setup_completed_at' => now(),
        'preferred_domain_name' => 'ayesha-fashion',
        'preferred_domain_extension' => '.shop',
    ])->save();
}

describe('the order', function () {
    it('sends a newly verified account to package selection, not to KYC', function () {
        $account = testBusinessAccount(AccountStatus::EmailVerificationPending);
        $account->owner->forceFill(['email_verified_at' => now(), 'mobile_verified_at' => now()])->save();

        app(AdvanceAccountPastVerification::class)->handle($account, 'Verified.');

        expect($account->fresh()->status)->toBe(AccountStatus::PackageSelectionPending);
    });

    it('sends an old link to the personal details page on to the next step, which asks nothing twice (D121)', function () {
        // Not paid yet: the package is next.
        $unpaid = testBusinessAccount(AccountStatus::PackageSelectionPending);
        $this->actingAs($unpaid->owner)
            ->get(route('onboarding.details.edit'))
            ->assertRedirect(route('packages.index', absolute: false));

        // KYC in: the business is next, never the name or country again.
        $account = onboardingApplicant();
        $this->actingAs($account->owner)
            ->get(route('onboarding.details.edit'))
            ->assertRedirect(route('onboarding.business.edit', absolute: false));
    });

    it('moves an account that stopped at personal details on to business, with nothing to fill in again (D121)', function () {
        // Under the old order this account was waiting on its personal details.
        $account = onboardingApplicant();
        $account->forceFill(['personal_details_completed_at' => null])->save();

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'business')
                ->where('progress.action.url', route('onboarding.business.edit', absolute: false)));

        $this->actingAs($account->owner)
            ->get(route('onboarding.business.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('onboarding/business'));
    });

    it('walks the stepper from identity straight to business and submit (D121)', function () {
        $account = onboardingApplicant();

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'business')
                ->where('progress.action.url', route('onboarding.business.edit', absolute: false))
                ->where('progress.steps', fn ($steps) => ! collect($steps)->contains('key', 'details')));
    });

    it('opens every step with the stepper, and drops it once the account is active', function () {
        $account = onboardingApplicant();

        foreach (['onboarding.status', 'onboarding.business.edit', 'kyc.create', 'kyc.history'] as $page) {
            $this->actingAs($account->owner)
                ->get(route($page))
                ->assertInertia(fn (Assert $inertia) => $inertia
                    ->has('onboarding.steps', 8)
                    ->where('onboarding.steps.5.state', 'current')
                    ->where('onboarding.action.url', route('onboarding.business.edit', absolute: false)));
        }

        $account->forceFill(['status' => AccountStatus::Active])->saveQuietly();

        $this->actingAs($account->owner->fresh())
            ->get(route('kyc.history'))
            ->assertInertia(fn (Assert $inertia) => $inertia->where('onboarding', null));
    });
});

describe('personal details', function () {
    it('has no page of its own: the name and country from registration are submitted as they are (D121)', function () {
        $account = onboardingApplicant();
        $account->owner->forceFill(['name' => 'Ayesha Rahman', 'country' => 'BD'])->save();
        $account->forceFill(['personal_details_completed_at' => null])->save();
        onboardingCompleteApplication($account);
        $account->forceFill(['personal_details_completed_at' => null])->save();

        // Nothing to save on a page that is gone.
        $this->actingAs($account->owner)->put('/onboarding/details', ['legal_name' => 'X'])->assertStatus(405);

        $this->actingAs($account->owner)
            ->get(route('onboarding.review.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('application.personal.legal_name', 'Ayesha Rahman')
                ->where('application.personal.complete', true));

        $this->actingAs($account->owner)
            ->post(route('onboarding.review.submit'), ['confirm' => 1])
            ->assertSessionHasNoErrors();

        expect($account->fresh()->hasSubmittedApplication())->toBeTrue();
    });

    it('points no page back at the personal details step that is gone (D121)', function () {
        // Its old address goes on to the next step, so a link to it from the
        // business page would only reload the business page.
        $linking = collect(File::allFiles(resource_path('js')))
            ->map(fn (SplFileInfo $file): string => str_replace(base_path().'/', '', $file->getPathname()))
            ->reject(fn (string $path): bool => str_starts_with($path, 'resources/js/routes/') || str_starts_with($path, 'resources/js/actions/'))
            ->filter(fn (string $path): bool => str_contains((string) file_get_contents(base_path($path)), 'OnboardingApplicationController.details'))
            ->values()
            ->all();

        expect($linking)->toBe([])
            ->and(__('onboarding.business.back', [], 'en'))->toBe('Back to identity verification')
            ->and(__('onboarding.business.back', [], 'bn'))->not->toContain('ব্যক্তিগত')
            ->and(trans()->has('onboarding.steps.details', 'en', false))->toBeFalse();
    });

    it('still saves a birth date and address an older app sends', function () {
        $account = onboardingApplicant();
        $chain = addressTestLocationChain();

        app(SavePersonalDetails::class)->handle($account, new PersonalDetails(
            legalName: 'Ayesha Rahman',
            country: 'BD',
            nationality: 'BD',
            dateOfBirth: '1992-04-12',
            bdAddress: [
                'division_id' => $chain['division']->id, 'district_id' => $chain['district']->id,
                'upazila_id' => $chain['upazila']->id, 'union_id' => $chain['union']->id,
                'detailed_address' => 'House 4, Road 2', 'postcode' => '1216',
            ],
        ));

        expect($account->owner->fresh()->date_of_birth->toDateString())->toBe('1992-04-12')
            ->and(SharedAddress::query()->where('owner_id', $account->id)->where('type', ClientAddressType::Residential->value)->exists())->toBeTrue();
    });
});

describe('business setup', function () {
    it('saves the business name and a preferred domain, buying nothing', function () {
        $account = onboardingApplicant();
        $account->forceFill(['personal_details_completed_at' => now()])->save();

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), onboardingBusinessPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('onboarding.review.show'));

        $account->refresh();

        expect($account->name)->toBe('Ayesha Fashion House')
            ->and($account->preferredDomain())->toBe('ayesha-fashion.shop')
            ->and($account->business_mobile)->toBeNull()
            ->and($account->business_email)->toBeNull()
            ->and(DB::table('website_domains')->count())->toBe(0);
    });

    it('accepts only an extension the admin offers', function () {
        $account = onboardingApplicant();
        $account->forceFill(['personal_details_completed_at' => now()])->save();

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), onboardingBusinessPayload(['domain_extension' => '.xyz']))
            ->assertSessionHasErrors('domain_extension');
    });

    it('stores a separate business mobile in E.164 once it is proved', function () {
        $account = onboardingApplicant();
        $account->forceFill(['personal_details_completed_at' => now()])->save();
        $payload = onboardingBusinessPayload(['use_personal_mobile' => false, 'mobile_country' => 'BD', 'mobile_number' => '01811112222']);

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), $payload)
            ->assertSessionHasErrors('mobile_number');

        expect($account->fresh()->business_setup_completed_at)->toBeNull();

        $account->forceFill(['business_mobile' => '+8801811112222', 'business_mobile_verified_at' => now()])->save();

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), $payload)
            ->assertSessionHasNoErrors();

        expect($account->fresh()->business_mobile)->toBe('+8801811112222')
            ->and($account->fresh()->business_setup_completed_at)->not->toBeNull();
    });
});

describe('submitting', function () {
    it('submits a complete application, which waits for KYC approval and a person', function () {
        $account = onboardingApplicant();
        onboardingCompleteApplication($account);

        $this->actingAs($account->owner)
            ->post(route('onboarding.review.submit'), ['confirm' => '1'])
            ->assertRedirect(route('onboarding.status'));

        expect($account->fresh()->application_submitted_at)->not->toBeNull()
            ->and($account->fresh()->status)->toBe(AccountStatus::KycSubmitted);

        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'approval')
                ->where('progress.action', null)
                ->where('progress.pending.heading', __('onboarding.pending.heading'))
                ->where('progress.pending.invoice_url', route('subscription.invoices.index', absolute: false)));
    });

    it('reaches Pending Verification once KYC is approved, and is not activated', function () {
        $account = onboardingApplicant(AccountStatus::KycUnderReview);
        onboardingCompleteApplication($account);
        $account->forceFill(['application_submitted_at' => now()])->save();

        app(ReviewKyc::class)->handle(
            KycSubmission::query()->where('business_account_id', $account->id)->sole()->forceFill(['status' => KycStatus::UnderReview]),
            KycDecision::approve(reviewerId: testPlatformStaff(PlatformRole::Admin)->id, internalNote: 'Good.'),
        );

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });

    it('refuses an incomplete application', function () {
        $account = onboardingApplicant();

        $this->actingAs($account->owner)
            ->post(route('onboarding.review.submit'), ['confirm' => '1'])
            ->assertSessionHasErrors('onboarding');

        expect($account->fresh()->application_submitted_at)->toBeNull();
    });

    it('closes the steps once submitted', function () {
        $account = onboardingApplicant();
        onboardingCompleteApplication($account);
        $account->forceFill(['application_submitted_at' => now()])->save();

        $this->actingAs($account->owner)
            ->get(route('onboarding.business.edit'))
            ->assertRedirect(route('onboarding.status'));
    });
});

describe('a reviewer asking for a correction', function () {
    it('sends the domain back, tells the partner exactly what to fix, and lets them resubmit', function () {
        $account = testAccountReadyForActivation();
        $reviewer = testPlatformStaff(PlatformRole::Admin);

        $this->actingAs($reviewer)
            ->post(route('admin.activations.send-back', $account), [
                'fields' => ['domain' => 'ready-shop.shop is registered by someone else'],
                'reason' => 'The preferred domain is already registered.',
                'feedback' => 'That domain is taken. Please choose another name.',
            ])
            ->assertSessionHasNoErrors();

        $account->refresh();

        expect($account->status)->toBe(AccountStatus::KycApproved)
            ->and($account->application_submitted_at)->toBeNull()
            ->and($account->business_setup_completed_at)->toBeNull()
            ->and($account->personal_details_completed_at)->not->toBeNull()
            ->and($account->correction_sections)->toBe(['domain']);

        Notification::assertSentTo($account->owner, ApplicationCorrectionRequested::class);

        // The status page names the field and the note, and leads to it.
        $this->actingAs($account->owner)
            ->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progress.current_step', 'business')
                ->where('progress.feedback', 'That domain is taken. Please choose another name.')
                ->where('progress.corrections', [[
                    'key' => 'domain',
                    'section' => 'domain',
                    'label' => 'Preferred domain',
                    'note' => 'ready-shop.shop is registered by someone else',
                ]]));

        // The business page shows it beside the domain.
        // What they gave before stays filled in; only the asked field is marked.
        $this->actingAs($account->owner)
            ->get(route('onboarding.business.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('business.name', $account->name)
                ->where('business.domain_name', 'ready-shop')
                ->where('correction.fields.0.key', 'domain')
                ->where('correction.fields.0.note', 'ready-shop.shop is registered by someone else'));
        // Saving the business answers it; submitting clears the request.
        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), [
                'name' => $account->name,
                'domain_name' => 'ready-shop-bd',
                'domain_extension' => '.shop',
                'use_personal_mobile' => true,
                'use_personal_email' => true,
                'has_address' => false,
            ])
            ->assertSessionHasNoErrors();

        expect($account->refresh()->correction_fields)->toBeNull()
            ->and($account->correction_sections)->toBeNull()
            ->and($account->preferredDomain())->toBe('ready-shop-bd.shop');

        $this->actingAs($account->owner)
            ->post(route('onboarding.review.submit'), ['confirm' => true])
            ->assertSessionHasNoErrors();

        expect($account->refresh()->hasSubmittedApplication())->toBeTrue()
            ->and($account->correction_feedback)->toBeNull();
    });

    it('fills in the reason and the partner\'s message when they are left empty', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->post(route('admin.activations.send-back', $account), [
                'fields' => ['business_name' => null, 'business_email' => null],
            ])
            ->assertSessionHasNoErrors();

        expect($account->refresh()->correction_sections)->toBe(['business'])
            ->and($account->correction_fields)->toEqual(['business_name' => null, 'business_email' => null])
            ->and($account->correction_feedback)->toBe(__('reasons.sent_back.application'));
    });

    it('shows the reviewer the whole application, and what can be sent back one by one', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('application.domain.address', 'ready-shop.shop')
                ->where('send_back.allowed', true)
                ->has('send_back.fields', count(ApplicationFields::FIELDS))
                ->where('send_back.kyc_sections', [])
                ->where('edit.business.name', $account->name));
    });

    it('gives the app the fields to fix too', function () {
        $account = testAccountReadyForActivation();
        app(RequestApplicationCorrection::class)->handle($account, testPlatformStaff(PlatformRole::Admin)->id, ['business_address' => 'No house number'], 'Address incomplete', 'Please complete your address.');

        Sanctum::actingAs($account->owner->refresh());

        $this->getJson(route('mobile.v1.onboarding.status'))
            ->assertOk()
            ->assertJsonPath('data.corrections.0.key', 'business_address')
            ->assertJsonPath('data.corrections.0.note', 'No house number');
    });
});

describe('registration', function () {
    it('takes a mobile from any country and keeps it in E.164', function () {
        $this->post(route('register.store'), [
            'name' => 'Karim Uddin',
            'email' => 'karim@example.com',
            'mobile_country' => 'GB',
            'mobile' => '07911 123456',
            'country' => 'GB',
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
        ])->assertSessionHasNoErrors();

        expect(User::query()->where('email', 'karim@example.com')->value('mobile'))->toBe('+447911123456');
    });

    it('refuses a number that is not a mobile of the chosen country', function () {
        $this->post(route('register.store'), [
            'name' => 'Karim Uddin',
            'email' => 'karim@example.com',
            'mobile_country' => 'BD',
            'mobile' => '12345',
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
        ])->assertSessionHasErrors('mobile');
    });
});
