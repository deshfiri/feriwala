<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycDocument;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycDocument;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → a partner's or vendor's KYC, managed on the same screen they fill in:
 * the cards and badges, a file or a number per document, then "Send for review"
 * for the KYC team to approve.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    Storage::fake('kyc');

    $this->staff = testPlatformStaff(PlatformRole::KycManager);
});

function manageKycType(string $key = 'nid'): KycDocumentType
{
    return KycDocumentType::factory()->key($key)->create(['audience' => KycAudience::Both]);
}

function manageKycFile(string $name = 'nid.pdf'): UploadedFile
{
    return UploadedFile::fake()->create($name, 100, 'application/pdf');
}

it('shows the partner\'s KYC as the cards they see, with the round\'s status', function () {
    manageKycType('nid');
    KycDocumentType::factory()->key('tin')->valueOnly('TIN')->optional()->create(['audience' => KycAudience::Both]);
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/kyc/manage')
            ->where('subject.kind', 'partner')
            ->where('subject.name', $account->name)
            ->where('submission.status', 'draft')
            ->where('submission.is_editable', true)
            ->where('requirements.0.key', 'nid')
            ->where('requirements.0.uploaded', null)
            ->where('requirements.1.key', 'tin')
            ->where('requirements.1.requires_value', true)
            ->where('endpoints.document', route('admin.accounts.kyc.documents.store', $account->public_id)));
});

it('is closed to staff without KYC access and to the partner themselves', function () {
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertForbidden();

    $this->actingAs($account->owner)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertForbidden();
});

it('uploads a document and saves a number on the partner\'s round, marked as added by staff', function () {
    manageKycType('nid');
    KycDocumentType::factory()->key('tin')->valueOnly('TIN')->create(['audience' => KycAudience::Both]);
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.documents.store', $account->public_id), ['document_type' => 'nid', 'file' => manageKycFile()])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.documents.store', $account->public_id), ['document_type' => 'tin', 'value' => '123456789012'])
        ->assertSessionHasNoErrors();

    $document = KycDocument::query()->firstOrFail();
    $round = KycSubmission::query()->where('business_account_id', $account->id)->firstOrFail();

    expect($document->uploaded_by_staff_id)->toBe($this->staff->id)
        ->and($document->kyc_submission_id)->toBe($round->id)
        ->and($round->fields()->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'kyc.document_uploaded_on_behalf')->where('actor_id', $this->staff->id)->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'kyc.value_recorded_on_behalf')->exists())->toBeTrue();

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('requirements.0.uploaded.name', 'nid.pdf')
            ->where('requirements.0.staff_uploaded', true));
});

it('refuses a document the round does not ask for', function () {
    manageKycType('nid');
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.documents.store', $account->public_id), ['document_type' => 'passport', 'file' => manageKycFile()])
        ->assertSessionHasErrors('file');

    expect(KycDocument::query()->count())->toBe(0);
});

it('sends the round for review only once everything required is in, then locks it', function () {
    manageKycType('nid');
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.submit', $account->public_id))
        ->assertSessionHasErrors('submission');

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.documents.store', $account->public_id), ['document_type' => 'nid', 'file' => manageKycFile()]);

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.submit', $account->public_id))
        ->assertSessionHasNoErrors();

    $round = KycSubmission::query()->where('business_account_id', $account->id)->firstOrFail();
    expect($round->status)->toBe(KycStatus::Submitted)
        ->and(DB::table('audit_logs')->where('action', 'kyc.submitted_on_behalf')->exists())->toBeTrue();

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('submission.is_editable', false)
            ->where('submission.review_url', route('admin.kyc.show', $round->public_id)));

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.documents.store', $account->public_id), ['document_type' => 'nid', 'file' => manageKycFile('again.pdf')])
        ->assertSessionHasErrors('file');
});

it('manages a vendor\'s KYC the same way', function () {
    manageKycType('trade_licence');
    $supplier = Supplier::factory()->kycPending()->create();
    $admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($admin)
        ->get(route('admin.suppliers.kyc.manage', $supplier->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('subject.kind', 'vendor')
            ->where('submission.is_editable', true)
            ->where('requirements.0.key', 'trade_licence'));

    $this->actingAs($admin)
        ->post(route('admin.suppliers.kyc.manage.documents', $supplier->public_id), ['document_type' => 'trade_licence', 'file' => manageKycFile('licence.pdf')])
        ->assertSessionHasNoErrors();

    expect(SupplierKycDocument::query()->firstOrFail()->uploaded_by_staff_id)->toBe($admin->id);

    $this->actingAs($admin)
        ->post(route('admin.suppliers.kyc.manage.submit', $supplier->public_id))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->get(route('admin.suppliers.kyc.manage', $supplier->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('submission.is_editable', false));

    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
        ->get(route('admin.suppliers.kyc.manage', $supplier->public_id))
        ->assertForbidden();
});

it('shows the default KYC batch and records each document on the batch\'s own slots', function () {
    manageKycType('nid');
    $admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $batch = manageKycDefaultBatch($admin);
    $account = testBusinessAccount(AccountStatus::KycPending);

    $props = $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('batch.name', $batch->name)
            ->has('batch.groups', 2)
            ->where('batch.groups.0.name', __('kyc.batch_form.identity_step'))
            ->where('batch.groups.1.name', 'Business')
            ->where('requirements', []))
        ->viewData('page')['props'];

    $passport = collect($props['batch']['groups'][0]['options'])->firstWhere('name', 'Passport');
    $slot = $passport['slots'][0]['key'];

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.evidence', [$account->public_id, 'choose']), ['group' => $props['batch']['groups'][0]['key'], 'requirement' => $passport['key']])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->staff)
        ->post(route('admin.accounts.kyc.evidence', [$account->public_id, 'file']), [
            'requirement' => $passport['key'],
            'slot' => $slot,
            'file' => UploadedFile::fake()->image('passport.jpg'),
        ])
        ->assertSessionHasNoErrors();

    $round = KycSubmission::query()->where('business_account_id', $account->id)->firstOrFail();

    expect($round->kyc_batch_version_id)->not->toBeNull()
        ->and($round->documents()->firstOrFail()->uploaded_by_staff_id)->toBe($this->staff->id)
        ->and(DB::table('audit_logs')->where('action', 'kyc.evidence_choose_on_behalf')->exists())->toBeTrue();
});

/** A batch switched on as its side's default, as the builder screens make it. */
function manageKycDefaultBatch(User $admin, string $audience = 'account'): KycBatch
{
    $image = ['evidence' => 'image', 'required' => true, 'mimes' => ['image/jpeg', 'image/png'], 'max_kb' => 2048];

    test()->actingAs($admin, 'web')->post(route('admin.kyc.batch-builder.store'), [
        'name' => $audience === 'account' ? 'Partner KYC' : 'Vendor KYC', 'audience' => $audience, 'selfie_mode' => 'disabled', 'selfie_allows_upload' => 0,
    ])->assertSessionHasNoErrors();

    $batch = KycBatch::query()->latest('id')->firstOrFail();

    test()->actingAs($admin, 'web')->put(route('admin.kyc.batch-builder.structure', $batch), ['groups' => [
        ['name' => 'Identity', 'rule' => 'any', 'required' => true, 'requirements' => [
            ['name' => 'National ID', 'required' => true, 'slots' => [
                ['label' => 'Front side', ...$image],
                ['label' => 'Back side', ...$image],
            ]],
            ['name' => 'Passport', 'required' => true, 'slots' => [['label' => 'Photo page', ...$image]]],
        ]],
        ['name' => 'Business', 'rule' => 'all', 'required' => true, 'requirements' => [
            ['name' => 'TIN', 'required' => true, 'slots' => [
                ['label' => 'TIN number', 'evidence' => 'value', 'required' => true, 'sensitive' => true],
            ]],
        ]],
    ]])->assertSessionHasNoErrors();

    test()->actingAs($admin, 'web')->patch(route('admin.kyc.batch-builder.active', $batch), ['is_active' => 1])->assertSessionHasNoErrors();
    test()->actingAs($admin, 'web')->patch(route('admin.kyc.batch-builder.default', $batch), ['is_default' => 1])->assertSessionHasNoErrors();

    return $batch->refresh();
}

it('puts an untouched second round of onboarding on the default batch, but keeps a re-verification\'s own list', function () {
    manageKycType('nid');
    $batch = manageKycDefaultBatch(testPlatformStaff(PlatformRole::SuperAdmin));
    $account = testBusinessAccount(AccountStatus::KycPending);

    // Sent back once already: the draft now open is the second round.
    KycSubmission::query()->create([
        'business_account_id' => $account->id,
        'status' => KycStatus::ResubmissionRequired,
        'round' => 1,
    ]);

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('batch.name', $batch->name)->where('requirements', []));

    expect(KycSubmission::query()->where('business_account_id', $account->id)->where('round', 2)->sole()->kyc_batch_version_id)->not->toBeNull();

    $other = testBusinessAccount(AccountStatus::Active);
    KycSubmission::query()->create([
        'business_account_id' => $other->id,
        'status' => KycStatus::Draft,
        'round' => 2,
        'purpose' => KycRoundPurpose::Reverification,
    ]);

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $other->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('batch', null));
});

it('shows the vendors\' default batch on a vendor\'s Manage KYC page, never the partners\'', function () {
    $admin = testPlatformStaff(PlatformRole::SuperAdmin);
    manageKycDefaultBatch($admin, 'account');
    $vendors = manageKycDefaultBatch($admin, 'supplier');
    $supplier = Supplier::factory()->kycPending()->create();

    $this->actingAs($admin)
        ->get(route('admin.suppliers.kyc.manage', $supplier->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('batch.name', $vendors->name)
            ->has('batch.groups', 2));
});

it('lets staff choose the country that issued the partner\'s document, recorded, as the partner does', function () {
    manageKycType('nid');
    $account = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($this->staff)
        ->get(route('admin.accounts.kyc.manage', $account->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('endpoints.issuing_country', route('admin.accounts.kyc.issuing-country', $account->public_id))
            ->has('issuing_countries')
            ->where('issuing_countries', fn ($countries) => collect($countries)->contains('value', 'BD')));

    $this->actingAs($this->staff)
        ->put(route('admin.accounts.kyc.issuing-country', $account->public_id), ['issuing_country' => 'np'])
        ->assertSessionHasNoErrors();

    $round = KycSubmission::query()->where('business_account_id', $account->id)->latest('id')->firstOrFail();

    expect($round->issuing_country)->toBe('NP')
        ->and(DB::table('audit_logs')->where('action', 'kyc.issuing_country_on_behalf')->where('actor_id', $this->staff->id)->exists())->toBeTrue();

    // Not a country.
    $this->actingAs($this->staff)
        ->put(route('admin.accounts.kyc.issuing-country', $account->public_id), ['issuing_country' => 'ZZ'])
        ->assertSessionHasErrors('issuing_country');

    // Not staff with KYC access.
    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
        ->put(route('admin.accounts.kyc.issuing-country', $account->public_id), ['issuing_country' => 'BD'])
        ->assertForbidden();

    expect($round->refresh()->issuing_country)->toBe('NP');
});
