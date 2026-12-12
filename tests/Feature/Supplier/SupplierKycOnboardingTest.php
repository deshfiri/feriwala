<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Supplier\Actions\NotifyExpiringSupplierDocuments;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Notifications\Account\ContactVerificationCode;
use App\Notifications\Supplier\SupplierDocumentExpiring;
use App\Notifications\Supplier\SupplierKycVerified;
use App\Support\Localization\InternationalMobile;
use App\Support\Localization\PhoneInput;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Supplier KYC under staff-run onboarding: verifying every document moves the
 * account to "awaiting approval" (activation stays a separate decision), each
 * document carries its own status and expiry, expiry reminders go out once,
 * and a KYC set can be aimed at a business type. Plus partner contact codes
 * and address numbers read through the shared phone service.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');
    Notification::fake();

    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** A live, default supplier batch: a passport photo and a typed TIN. */
function onboardingBatch(User $admin, string $name = 'Supplier ID', array $rules = [], bool $default = true): KycBatch
{
    test()->actingAs($admin, 'web')->post(route('admin.kyc.batch-builder.store'), [
        'name' => $name, 'audience' => 'supplier', 'selfie_mode' => 'disabled', 'selfie_allows_upload' => 0,
    ])->assertSessionHasNoErrors();

    $batch = KycBatch::query()->latest('id')->firstOrFail();

    test()->actingAs($admin, 'web')->put(route('admin.kyc.batch-builder.structure', $batch), ['groups' => [[
        'name' => 'Papers', 'rule' => 'all', 'required' => true,
        'requirements' => [
            ['name' => 'Passport', 'required' => true, 'slots' => [
                ['label' => 'Photo page', 'evidence' => 'image', 'required' => true, 'mimes' => ['image/jpeg', 'image/png'], 'max_kb' => 2048],
            ]],
            ['name' => 'TIN', 'required' => true, 'slots' => [
                ['label' => 'TIN number', 'evidence' => 'value', 'required' => true, 'sensitive' => true],
            ]],
        ],
    ]]])->assertSessionHasNoErrors();

    if ($rules !== []) {
        test()->actingAs($admin, 'web')->patch(route('admin.kyc.batch-builder.update', $batch), [
            'name' => $name, 'audience' => 'supplier', 'selfie_mode' => 'disabled', 'selfie_allows_upload' => 0,
            'rules' => $rules,
        ])->assertSessionHasNoErrors();
    }

    test()->actingAs($admin, 'web')->patch(route('admin.kyc.batch-builder.active', $batch), ['is_active' => 1])->assertSessionHasNoErrors();

    if ($default) {
        test()->actingAs($admin, 'web')->patch(route('admin.kyc.batch-builder.default', $batch), ['is_default' => 1])->assertSessionHasNoErrors();
    }

    return $batch->refresh();
}

function onboardingKey(KycBatch $batch, string $name): string
{
    return (string) KycDocumentType::query()->where('kyc_batch_id', $batch->id)->where('name', $name)->value('key');
}

/** A Supplier that has sent everything the batch asks for. */
function onboardingSubmitted(KycBatch $batch, array $attributes = []): Supplier
{
    $supplier = supplierTestSignIn(Supplier::factory()->kycPending()->create($attributes));

    test()->get(route('supplier.kyc.create'));
    test()->post(route('supplier.kyc.evidence.file'), ['requirement' => onboardingKey($batch, 'Passport'), 'slot' => 'photo_page', 'file' => UploadedFile::fake()->image('p.jpg')->size(100)]);
    test()->post(route('supplier.kyc.evidence.value'), ['requirement' => onboardingKey($batch, 'TIN'), 'slot' => 'tin_number', 'value' => '123456789012']);
    test()->post(route('supplier.kyc.submit'), ['confirm' => 1])->assertSessionHasNoErrors();

    return $supplier->refresh();
}

it('waits for approval once every document is verified, and only then may be activated', function () {
    $batch = onboardingBatch($this->admin);
    $supplier = onboardingSubmitted($batch);
    $expiry = CarbonImmutable::today()->addYear()->toDateString();

    $this->actingAs($this->admin, 'web')->post(route('admin.suppliers.kyc.evidence-review', $supplier), ['verdicts' => [
        ['requirement' => onboardingKey($batch, 'Passport'), 'slot' => 'photo_page', 'status' => 'accepted', 'expires_on' => $expiry, 'internal_note' => 'Checked against the original.'],
    ]])->assertSessionHasNoErrors();

    // One document still to judge: nothing moves yet.
    expect($supplier->fresh()->status)->toBe(SupplierStatus::UnderReview);

    $this->actingAs($this->admin, 'web')->post(route('admin.suppliers.kyc.evidence-review', $supplier), ['verdicts' => [
        ['requirement' => onboardingKey($batch, 'TIN'), 'slot' => 'tin_number', 'status' => 'accepted'],
    ]])->assertSessionHasNoErrors();

    $fresh = $supplier->fresh();
    expect($fresh->status)->toBe(SupplierStatus::AwaitingApproval)
        ->and($fresh->kyc_verified_at)->not->toBeNull();
    Notification::assertSentTo($supplier, SupplierKycVerified::class);

    // The review page shows each document's standing after the decision.
    $this->actingAs($this->admin, 'web')->get(route('admin.suppliers.kyc.review', $supplier))
        ->assertInertia(fn (Assert $page) => $page
            ->where('supplier.status', 'awaiting_approval')
            ->where('documents.0.status', 'verified')
            ->where('documents.0.expires_on', $expiry)
            ->where('documents.0.internal_note', 'Checked against the original.'));

    // Verified documents are not an active account: that is its own decision.
    expect($fresh->isOperational())->toBeFalse();

    $this->actingAs($this->admin, 'web')->post(route('admin.suppliers.approval.store', $supplier))->assertSessionHasNoErrors();

    expect($supplier->fresh()->status)->toBe(SupplierStatus::Approved);
});

it('reminds the Supplier once before a document expires, and once after', function () {
    $batch = onboardingBatch($this->admin);
    $supplier = onboardingSubmitted($batch);

    $this->actingAs($this->admin, 'web')->post(route('admin.suppliers.kyc.evidence-review', $supplier), ['verdicts' => [
        ['requirement' => onboardingKey($batch, 'Passport'), 'slot' => 'photo_page', 'status' => 'accepted', 'expires_on' => CarbonImmutable::today()->addDays(10)->toDateString()],
    ]])->assertSessionHasNoErrors();

    $notify = app(NotifyExpiringSupplierDocuments::class);

    expect($notify->handle())->toBe(1)
        ->and($notify->handle())->toBe(0);

    // A month and a day later it has expired: one more reminder, then none.
    expect($notify->handle(CarbonImmutable::today()->addDays(11)))->toBe(1)
        ->and($notify->handle(CarbonImmutable::today()->addDays(12)))->toBe(0);

    Notification::assertSentToTimes($supplier, SupplierDocumentExpiring::class, 2);

    $this->actingAs($this->admin, 'web')->get(route('admin.suppliers.index'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.expiring_documents', 1));
});

it('asks a Supplier for the KYC set aimed at its business type', function () {
    $general = onboardingBatch($this->admin, 'General');
    $companies = onboardingBatch($this->admin, 'Companies', [['business_type' => 'private_limited', 'country' => 'BD']], default: false);

    $company = supplierTestSignIn(Supplier::factory()->kycPending()->create(['business_type' => 'private_limited', 'country_code' => 'BD']));
    $this->get(route('supplier.kyc.create'))->assertOk();
    expect($company->kycSubmissions()->first()->kyc_batch_id)->toBe($companies->id);

    $trader = supplierTestSignIn(Supplier::factory()->kycPending()->create(['business_type' => 'sole_proprietorship']));
    $this->get(route('supplier.kyc.create'))->assertOk();
    expect($trader->kycSubmissions()->first()->kyc_batch_id)->toBe($general->id);
});

it('lets staff send a partner an email code from the account page, recorded in the history', function () {
    $account = testBusinessAccount();
    $owner = $account->owner;
    $owner->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($this->admin, 'web')->post(route('admin.accounts.contact.code', [$account, 'email']))
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($owner, ContactVerificationCode::class);
    expect(ContactVerificationEvent::query()->where('identity_type', 'user')->where('event', 'code_sent')->exists())->toBeTrue();

    // The partner's own staff cannot use the staff tools on their own account.
    $this->actingAs($owner, 'web')->post(route('admin.accounts.contact.code', [$account, 'email']))->assertForbidden();
});

it('reads phone numbers from any form the same way: a country and a number, into E.164', function () {
    $request = Request::create('/', 'POST', [
        'contact_mobile' => '01712-345678', 'contact_mobile_country' => 'BD',
        'courier_phone' => '07400 123456', 'courier_phone_country' => 'GB',
        'mobile' => '+8801812345678',
        'broken' => '12345', 'broken_country' => 'BD',
    ]);

    PhoneInput::normalise($request, [
        'contact_mobile' => 'contact_mobile_country',
        'courier_phone' => 'courier_phone_country',
        'mobile' => 'mobile_country',
        'broken' => 'broken_country',
    ]);

    expect($request->input('contact_mobile'))->toBe('+8801712345678')
        ->and($request->input('courier_phone'))->toBe('+447400123456')
        ->and($request->input('mobile'))->toBe('+8801812345678')
        // What cannot be read is left for the form's own rule to refuse.
        ->and($request->input('broken'))->toBe('12345');

    $this->get(route('supplier.login'))->assertOk();
    expect(app(InternationalMobile::class)->options())->not->toBeEmpty();
});
