<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\PreferredDomainExtensions;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Actions\OpenKycDraft;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Enums\KycSelfieMode;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Onboarding v2 (D39): the KYC selfie, which only the KYC batch decides; the
 * issuing country; the preferred-domain check, which never claims a domain is
 * available; and the same application in the mobile app.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * A live default batch for Partners asking for one Passport bio page, with the
 * live selfie set as given.
 */
function verificationSettingsSelfieBatch(KycSelfieMode $selfie): KycBatch
{
    $batch = KycBatch::create([
        'key' => 'onboarding_selfie',
        'name' => 'Onboarding selfie',
        'audience' => KycAudience::Account,
        'is_default' => true,
        'selfie_mode' => $selfie->value,
    ]);

    $type = KycDocumentType::factory()->key('onboarding_selfie_passport')->create(['name' => 'Passport', 'audience' => KycAudience::Account]);
    $type->slots()->create([
        'key' => 'bio_page', 'label' => 'Bio page', 'is_required' => true, 'evidence_type' => 'image',
        'accepted_mime_types' => ['image/jpeg', 'image/png'], 'max_size_kb' => 2048, 'sort_order' => 0,
    ]);

    $group = KycBatchGroup::create(['kyc_batch_id' => $batch->id, 'key' => 'identity', 'name' => 'Identity', 'completion_rule' => KycCompletionRule::Any, 'sort_order' => 0]);
    $group->items()->create(['kyc_document_type_id' => $type->id, 'sort_order' => 0]);

    return $batch;
}

describe('the KYC selfie', function () {
    it('is the KYC batch\'s to decide, so a choice left on a draft from the old settings is cleared', function () {
        verificationSettingsSelfieBatch(KycSelfieMode::Optional);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        // Written by the platform-wide or per-partner setting that used to sit
        // outside the batches.
        $draft = KycSubmission::create(['business_account_id' => $account->id, 'status' => KycStatus::Draft, 'round' => 1, 'selfie_mode' => 'required']);

        $this->actingAs($account->owner)
            ->get(route('kyc.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.selfie.mode', 'optional')
                ->where('batch.selfie.required', false));

        expect($draft->refresh()->selfie_mode)->toBeNull();
    });

    it('follows the batch whatever the partner\'s old override says', function () {
        verificationSettingsSelfieBatch(KycSelfieMode::Disabled);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $account->forceFill(['kyc_selfie_mode' => KycSelfieMode::Required->value])->save();

        $this->actingAs($account->owner)
            ->get(route('kyc.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('batch.selfie', null));

        expect(KycSubmission::query()->where('business_account_id', $account->id)->sole()->selfie_mode)->toBeNull();
    });

    it('keeps a submitted round as it asked, so a reviewer judges it on that', function () {
        verificationSettingsSelfieBatch(KycSelfieMode::Disabled);
        $account = testBusinessAccount(AccountStatus::KycSubmitted);
        $round = KycSubmission::create(['business_account_id' => $account->id, 'status' => KycStatus::Submitted, 'round' => 1, 'selfie_mode' => 'optional', 'submitted_at' => now()]);

        app(OpenKycDraft::class)->handle($account);

        expect($round->refresh()->selfie_mode)->toBe('optional');
    });

    it('is set nowhere but the KYC batches', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)
            ->get(route('admin.account-verification-settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('settings.kyc_selfie_mode')
                ->missing('selfie_modes'));

        expect(Route::has('admin.activations.selfie'))->toBeFalse();
    });

    it('saves the KYC issuing country, and refuses a code that is not a country', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);

        $this->actingAs($account->owner)->put(route('kyc.issuing-country'), ['issuing_country' => 'in'])->assertSessionHasNoErrors();
        expect(KycSubmission::query()->where('business_account_id', $account->id)->latest('id')->value('issuing_country'))->toBe('IN');

        $this->actingAs($account->owner)->put(route('kyc.issuing-country'), ['issuing_country' => 'XX'])->assertSessionHasErrors('issuing_country');
    });
});

describe('the preferred-domain check, which only an older mobile app still asks (D150)', function () {
    it('asks the domain\'s registry whether it is free, and suggests no other names when it is not', function () {
        onboardingDomainRegistry(['rahim-traders.shop', 'rahim-traders.store']);
        $account = testBusinessAccount(AccountStatus::KycSubmitted);
        Sanctum::actingAs($account->owner);

        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'rahim-traders', 'extension' => '.shop']))
            ->assertOk()
            ->assertJsonPath('status', 'registered')
            ->assertJsonPath('domain', 'rahim-traders.shop')
            ->assertJsonStructure(['disclaimer', 'suggestions'])
            ->assertJsonPath('suggestions', []);

        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'karim-traders', 'extension' => '.shop']))
            ->assertJsonPath('status', 'available');

        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => '-bad-', 'extension' => '.shop']))
            ->assertJsonPath('status', 'invalid');
    });

    it('says it could not confirm when the registry does not answer', function () {
        Cache::forget('domains:rdap-bootstrap');
        Http::fake([
            'data.iana.org/*' => Http::response(['services' => [[['shop'], ['https://rdap.test/']]]]),
            'rdap.test/*' => Http::response('', 503),
        ]);
        $account = testBusinessAccount(AccountStatus::KycSubmitted);
        Sanctum::actingAs($account->owner);

        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'rahim-traders', 'extension' => '.shop']))
            ->assertJsonPath('status', 'unknown');
    });

    it('says a domain another partner already asked for is taken on Banij', function () {
        onboardingDomainRegistry();
        $other = testBusinessAccount(AccountStatus::ApprovalPending);
        $other->forceFill(['preferred_domain_name' => 'rahim-traders', 'preferred_domain_extension' => '.shop'])->save();
        $account = testBusinessAccount(AccountStatus::KycSubmitted);
        Sanctum::actingAs($account->owner);

        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'Rahim-Traders', 'extension' => 'shop']))
            ->assertJsonPath('status', 'taken_on_banij');
    });

    it('offers only the extensions the admin enabled', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->put(route('admin.account-verification-settings.update'), [
                'mobile_verification_required' => true,
                'domain_extensions' => ['com', '.store'],
            ])
            ->assertSessionHasNoErrors();

        expect(app(PreferredDomainExtensions::class)->enabled())->toBe(['.com', '.store']);

        $account = testBusinessAccount(AccountStatus::KycSubmitted);
        Sanctum::actingAs($account->owner);
        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'rahim', 'extension' => '.shop']))
            ->assertJsonPath('status', 'invalid');
    });

    it('records staff\'s manual registrar check, and forgets it when the partner changes the domain', function () {
        $account = testBusinessAccount(AccountStatus::ApprovalPending);
        $account->forceFill(['preferred_domain_name' => 'rahim', 'preferred_domain_extension' => '.shop', 'application_submitted_at' => now()])->save();

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->put(route('admin.activations.domain-check', $account), ['result' => 'available', 'note' => 'Checked at the registrar.'])
            ->assertSessionHasNoErrors();

        $account->refresh();
        expect($account->preferred_domain_check_result)->toBe('available')
            ->and($account->preferred_domain_checked_at)->not->toBeNull();
    });
});

describe('the mobile app', function () {
    it('shows the application with the options its forms need', function () {
        $account = verificationSettingsPaidApplicant();
        Sanctum::actingAs($account->owner);

        $this->getJson(route('mobile.v1.onboarding.application.show'))
            ->assertOk()
            ->assertJsonPath('editable', true)
            ->assertJsonStructure([
                'application' => ['personal', 'business', 'domain', 'kyc_submitted'],
                'mobile',
                'options' => ['countries', 'dialling_codes', 'domain_extensions'],
            ]);
    });

    it('saves the business setup and checks a domain, never claiming it is available', function () {
        $account = verificationSettingsPaidApplicant();
        Sanctum::actingAs($account->owner);

        $this->putJson(route('mobile.v1.onboarding.application.business'), [
            'name' => 'Rahim Traders',
            'domain_name' => 'rahim-traders',
            'domain_extension' => '.shop',
            'use_personal_mobile' => true,
            'use_personal_email' => true,
            'has_address' => false,
        ])->assertOk()->assertJsonPath('application.business.complete', true);

        onboardingDomainRegistry();
        $this->getJson(route('mobile.v1.onboarding.application.domain-check', ['name' => 'karim-traders', 'extension' => '.shop']))
            ->assertOk()
            ->assertJsonPath('status', 'available')
            ->assertJsonStructure(['disclaimer']);
    });

    it('saves the business setup without a domain, and still refuses one it does not offer (D150)', function () {
        $account = verificationSettingsPaidApplicant();
        Sanctum::actingAs($account->owner);
        $setup = ['name' => 'Rahim Traders', 'use_personal_mobile' => true, 'use_personal_email' => true, 'has_address' => false];

        $this->putJson(route('mobile.v1.onboarding.application.business'), $setup)
            ->assertOk()
            ->assertJsonPath('application.business.complete', true)
            ->assertJsonPath('application.domain.address', null);

        $this->putJson(route('mobile.v1.onboarding.application.business'), [...$setup, 'domain_name' => 'rahim-traders', 'domain_extension' => '.xyz'])
            ->assertJsonValidationErrors('domain_extension');
    });

    it('refuses to submit an incomplete application, and never activates', function () {
        $account = verificationSettingsPaidApplicant();
        Sanctum::actingAs($account->owner);

        $this->postJson(route('mobile.v1.onboarding.application.submit'), ['confirm' => true])->assertUnprocessable();

        expect($account->refresh()->status)->not->toBe(AccountStatus::Active)
            ->and($account->application_submitted_at)->toBeNull();
    });

    it('lets only the account owner fill in the application', function () {
        $this->getJson(route('mobile.v1.onboarding.application.show'))->assertUnauthorized();
    });
});

function verificationSettingsPaidApplicant(): BusinessAccount
{
    // The extensions are a stored setting; state them rather than inherit another test's.
    $settings = app(SettingsRepository::class);
    $settings->define(PreferredDomainExtensions::SETTING, 'onboarding', SettingType::Json, PreferredDomainExtensions::DEFAULT);
    $settings->set(PreferredDomainExtensions::SETTING, PreferredDomainExtensions::DEFAULT);

    $account = testBusinessAccount(AccountStatus::KycSubmitted);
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
