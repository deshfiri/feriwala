<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Actions\ManageKycBatches;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchScope;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Supplier\SupplierApproved;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SupplierKycBatchSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The default Supplier KYC batch (Identity: any one of NID, Passport, Driving
 * Licence; Business: Trade Licence, TIN, BIN, each required, optional or off),
 * pinned from the moment a Supplier is added; the KYC shown while adding one;
 * one-click "Complete & activate" for Suppliers; and the staff-set first
 * password for Partners.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');

    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->manager = testPlatformStaff(PlatformRole::SupplierManager);
});

function supplierKycDefaultsBatch(): KycBatch
{
    return KycBatch::query()->where('key', SupplierKycBatchSeeder::KEY)->sole();
}

/**
 * The structure the builder would post for the seeded batch, with ids, so a
 * change is made the way staff make it.
 *
 * @return array<int, array<string, mixed>>
 */
function supplierKycDefaultsStructure(KycBatch $batch): array
{
    $batch->load('groups.items.requirement.slots');

    return $batch->groups->map(fn ($group) => [
        'id' => $group->public_id,
        'name' => $group->name,
        'selector_label' => $group->selector_label,
        'rule' => $group->completion_rule->value,
        'minimum' => $group->minimum_required,
        'required' => $group->is_required,
        'requirements' => $group->items->map(fn ($item) => [
            'id' => $item->requirement->public_id,
            'name' => $item->requirement->name,
            'required' => $item->is_required,
            'enabled' => $item->requirement->is_active,
            'slots' => $item->requirement->slots->map(fn ($slot) => [
                'id' => $slot->public_id,
                'label' => $slot->label,
                'required' => $slot->is_required,
                'evidence' => $slot->evidence_type->value,
                'mimes' => $slot->accepted_mime_types,
                'max_kb' => $slot->max_size_kb,
                'value_label' => $slot->value_label,
            ])->all(),
        ])->all(),
    ])->all();
}

function supplierKycDefaultsPayload(array $overrides = []): array
{
    return [
        'contact_person_name' => 'Jamal Uddin',
        'email' => 'jamal@example.com',
        'mobile_country' => 'BD',
        'mobile' => '01812-345678',
        'business_name' => 'Acme Wholesale',
        'business_type' => 'private_limited',
        'country_code' => 'BD',
        'business_address' => '12 Motijheel, Dhaka',
        'business_address_place' => testVendorPlace(),
        'password_mode' => 'set',
        'password' => testStrongPassword(),
        'password_confirmation' => testStrongPassword(),
        'must_change_password' => '1',
        'reason' => 'Onboarded at the office.',
        ...$overrides,
    ];
}

function supplierKycDefaultsSupplier(array $overrides = []): Supplier
{
    test()->actingAs(test()->manager)
        ->post(route('admin.suppliers.store'), supplierKycDefaultsPayload($overrides))
        ->assertSessionHasNoErrors();

    return Supplier::query()->latest('id')->firstOrFail();
}

describe('the default Supplier KYC batch', function () {
    it('is seeded published, switched on and the Supplier default, with identity and business sections', function () {
        $this->seed(SupplierKycBatchSeeder::class);

        $batch = supplierKycDefaultsBatch();
        $definition = $batch->latestVersion()->definition;
        [$identity, $business] = $definition['groups'];

        expect($batch->audience->value)->toBe('supplier')
            ->and($batch->is_active)->toBeTrue()
            ->and($batch->is_default)->toBeTrue()
            ->and($batch->published_version)->toBe(1)
            ->and($identity['name'])->toBe('Identity Verification')
            ->and($identity['rule'])->toBe('any')
            ->and($identity['required'])->toBeTrue()
            ->and(array_column($identity['requirements'], 'name'))->toBe(['National ID', 'Passport', 'Driving Licence'])
            ->and($business['name'])->toBe('Business Verification')
            ->and(array_column($business['requirements'], 'name'))->toBe(['Trade Licence', 'TIN', 'BIN'])
            ->and(array_column($business['requirements'], 'required'))->toBe([false, false, false])
            // Nothing in it is owed, so the section itself is optional.
            ->and($business['required'])->toBeFalse();
    });

    it('is never duplicated, and keeps what staff changed', function () {
        $this->seed(SupplierKycBatchSeeder::class);
        $batch = supplierKycDefaultsBatch();

        // Staff make TIN required and switch BIN off.
        $structure = supplierKycDefaultsStructure($batch);
        $structure[1]['requirements'][1]['required'] = true;
        $structure[1]['requirements'][2]['enabled'] = false;
        app(SaveKycBatchStructure::class)->handle($batch, $structure, $this->superAdmin);

        $before = [KycBatch::query()->count(), KycDocumentType::query()->count(), DB::table('kyc_requirement_slots')->count(), DB::table('kyc_batch_versions')->count()];

        $this->seed(SupplierKycBatchSeeder::class);

        $tin = KycDocumentType::query()->where('kyc_batch_id', $batch->id)->where('name', 'TIN')->sole();
        $bin = KycDocumentType::query()->where('kyc_batch_id', $batch->id)->where('name', 'BIN')->sole();

        expect([KycBatch::query()->count(), KycDocumentType::query()->count(), DB::table('kyc_requirement_slots')->count(), DB::table('kyc_batch_versions')->count()])->toBe($before)
            ->and($batch->groups()->where('key', 'business_verification')->sole()->items()->where('kyc_document_type_id', $tin->id)->value('is_required'))->toBeTrue()
            ->and($bin->is_active)->toBeFalse();
    });

    it('does not take over from a default staff already chose', function () {
        $theirs = KycBatch::create(['key' => 'their_supplier_kyc', 'name' => 'Our Supplier KYC', 'audience' => 'supplier', 'is_active' => true]);
        app(SaveKycBatchStructure::class)->handle($theirs, [[
            'name' => 'Identity', 'rule' => 'all', 'required' => true,
            'requirements' => [['name' => 'NID', 'required' => true, 'slots' => [['label' => 'Front', 'required' => true, 'evidence' => 'image']]]],
        ]], $this->superAdmin);
        $theirs->refresh();
        app(ManageKycBatches::class)->activate($theirs, $this->superAdmin);
        app(ManageKycBatches::class)->setDefault($theirs->refresh(), true, $this->superAdmin);

        $this->seed(SupplierKycBatchSeeder::class);

        expect(supplierKycDefaultsBatch()->is_default)->toBeFalse()
            ->and(supplierKycDefaultsBatch()->is_active)->toBeTrue()
            ->and($theirs->refresh()->is_default)->toBeTrue();
    });

    it('waits, without failing, until there is a Super Admin to build it for', function () {
        DB::table('model_has_roles')->delete();

        $this->seed(SupplierKycBatchSeeder::class);

        expect(KycBatch::query()->where('key', SupplierKycBatchSeeder::KEY)->exists())->toBeFalse();
    });
});

describe('each business document: required, optional or off', function () {
    it('leaves a switched-off document out of what applicants meet, and keeps it in the builder', function () {
        $this->seed(SupplierKycBatchSeeder::class);
        $batch = supplierKycDefaultsBatch();

        $structure = supplierKycDefaultsStructure($batch);
        $structure[1]['requirements'][0]['required'] = true;   // Trade Licence: required
        $structure[1]['requirements'][2]['enabled'] = false;   // BIN: off

        $this->actingAs($this->superAdmin)
            ->put(route('admin.kyc.batch-builder.structure', $batch), ['groups' => $structure])
            ->assertSessionHasNoErrors();

        $business = app(BuildBatchDefinition::class)->handle($batch->refresh())['groups'][1];

        expect(array_column($business['requirements'], 'name'))->toBe(['Trade Licence', 'TIN'])
            ->and(array_column($business['requirements'], 'required'))->toBe([true, false])
            // One document owed: the section is required again.
            ->and($business['required'])->toBeTrue();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.kyc.batch-builder.edit', $batch))
            ->assertInertia(fn (Assert $page) => $page
                ->where('groups.1.requirements.2.name', 'BIN')
                ->where('groups.1.requirements.2.enabled', false)
                ->where('groups.1.requirements.0.enabled', true));
    });

    it('leaves out a section whose every document is off', function () {
        $this->seed(SupplierKycBatchSeeder::class);
        $batch = supplierKycDefaultsBatch();

        $structure = supplierKycDefaultsStructure($batch);
        foreach (array_keys($structure[1]['requirements']) as $index) {
            $structure[1]['requirements'][$index]['enabled'] = false;
        }
        app(SaveKycBatchStructure::class)->handle($batch, $structure, $this->superAdmin);

        $definition = app(BuildBatchDefinition::class)->handle($batch->refresh());

        expect(array_column($definition['groups'], 'name'))->toBe(['Identity Verification'])
            ->and(app(BuildBatchDefinition::class)->problems($definition))->toBe([]);
    });
});

describe('adding a Supplier', function () {
    it('pins the new Supplier\'s KYC round to the default Supplier KYC at once', function () {
        $this->seed(SupplierKycBatchSeeder::class);

        $supplier = supplierKycDefaultsSupplier();
        $round = $supplier->kycSubmissions()->sole();

        expect($round->kyc_batch_id)->toBe(supplierKycDefaultsBatch()->id)
            ->and($round->kyc_batch_version_id)->toBe(supplierKycDefaultsBatch()->latestVersion()->id);
    });

    it('shows the KYC the Supplier will meet, following the business type', function () {
        $this->seed(SupplierKycBatchSeeder::class);

        $this->actingAs($this->manager)
            ->getJson(route('admin.suppliers.kyc-preview', ['business_type' => 'private_limited', 'country_code' => 'BD']))
            ->assertOk()
            ->assertJsonPath('batch.name', 'Vendor KYC')
            ->assertJsonPath('source', 'default')
            ->assertJsonPath('groups.0.name', 'Identity Verification')
            ->assertJsonPath('groups.0.rule', 'any')
            ->assertJsonPath('groups.1.required', false)
            ->assertJsonPath('groups.1.requirements.2.name', 'BIN');

        // A batch aimed at one business type wins for that type only.
        $aimed = KycBatch::create(['key' => 'llc_kyc', 'name' => 'LLC KYC', 'audience' => 'supplier', 'is_active' => true]);
        app(SaveKycBatchStructure::class)->handle($aimed, [[
            'name' => 'Company papers', 'rule' => 'all', 'required' => true,
            'requirements' => [['name' => 'Incorporation', 'required' => true, 'slots' => [['label' => 'Certificate', 'required' => true, 'evidence' => 'file']]]],
        ]], $this->superAdmin);
        app(ManageKycBatches::class)->activate($aimed->refresh(), $this->superAdmin);
        KycBatchScope::create(['kyc_batch_id' => $aimed->id, 'business_type' => 'private_limited']);

        $this->actingAs($this->manager)
            ->getJson(route('admin.suppliers.kyc-preview', ['business_type' => 'private_limited']))
            ->assertJsonPath('batch.name', 'LLC KYC')
            ->assertJsonPath('source', 'rule');

        $this->actingAs($this->manager)
            ->getJson(route('admin.suppliers.kyc-preview', ['business_type' => 'sole_proprietorship']))
            ->assertJsonPath('batch.name', 'Vendor KYC');
    });

    it('keeps the KYC preview to those who may add Suppliers', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ReportViewer))
            ->getJson(route('admin.suppliers.kyc-preview'))
            ->assertForbidden();
    });
});

describe('Complete & activate, for Suppliers', function () {
    it('confirms the contacts, approves KYC and activates in one step, recorded', function () {
        Notification::fake();
        $this->seed(SupplierKycBatchSeeder::class);
        $supplier = supplierKycDefaultsSupplier();

        $this->actingAs($this->manager)
            ->get(route('admin.suppliers.show', $supplier))
            ->assertInertia(fn (Assert $page) => $page->where('supplier.can_complete', true));

        $this->actingAs($this->manager)
            ->post(route('admin.suppliers.complete', $supplier), ['reason' => 'Checked papers at the office.'])
            ->assertSessionHasNoErrors();

        $supplier->refresh();
        $round = $supplier->kycSubmissions()->sole();
        $audit = AuditLog::query()->where('action', 'supplier.completed_manually')->sole();

        expect($supplier->status)->toBe(SupplierStatus::Approved)
            ->and($supplier->isOperational())->toBeTrue()
            ->and($supplier->email_verified_at)->not->toBeNull()
            ->and($round->status->value)->toBe('approved')
            ->and($audit->reason)->toBe('Checked papers at the office.')
            ->and($audit->before['status'])->toBe('verification_pending')
            ->and($audit->after['kyc_without_documents'])->toBeTrue();

        Notification::assertSentTo($supplier, SupplierApproved::class);

        // Done once; not offered again.
        $this->actingAs($this->manager)
            ->get(route('admin.suppliers.show', $supplier))
            ->assertInertia(fn (Assert $page) => $page->where('supplier.can_complete', false));
        $this->actingAs($this->manager)
            ->post(route('admin.suppliers.complete', $supplier), ['reason' => 'Again.'])
            ->assertSessionHasErrors('reason');
    });

    it('refuses while KYC the Supplier gave is not yet verified, and changes nothing', function () {
        $this->seed(SupplierKycBatchSeeder::class);
        $supplier = supplierKycDefaultsSupplier();

        // The Supplier has started the batch: picked their identity document.
        $supplier->kycSubmissions()->sole()->forceFill(['selections' => ['identity_verification' => ['national_id']]])->save();

        $this->actingAs($this->manager)
            ->post(route('admin.suppliers.complete', $supplier), ['reason' => 'Checked.'])
            ->assertSessionHasErrors('reason');

        expect($supplier->refresh()->status)->toBe(SupplierStatus::VerificationPending)
            ->and($supplier->email_verified_at)->toBeNull();
    });

    it('needs a reason, and the permission to decide Suppliers', function () {
        $supplier = supplierKycDefaultsSupplier();

        $this->actingAs($this->manager)
            ->post(route('admin.suppliers.complete', $supplier), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs(testPlatformStaff(PlatformRole::ReportViewer))
            ->post(route('admin.suppliers.complete', $supplier), ['reason' => 'Checked.'])
            ->assertForbidden();

        expect($supplier->refresh()->status)->toBe(SupplierStatus::VerificationPending);
    });
});

describe('Add Partner with a password set by staff', function () {
    it('sets the password, hashed, and sends no setup link', function () {
        Notification::fake();

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->post(route('admin.accounts.store'), [
                'name' => 'Rahim Uddin',
                'business_name' => 'Rahim Traders',
                'email' => 'rahim@example.com',
                'mobile' => '+8801712345678',
                'country' => 'BD',
                'reason' => 'Walk-in customer onboarded at the office.',
                'password_mode' => 'set',
                'password' => testStrongPassword(),
                'password_confirmation' => testStrongPassword(),
            ])
            ->assertSessionHasNoErrors();

        $owner = BusinessAccount::query()->where('name', 'Rahim Traders')->sole()->owner;
        $created = AuditLog::query()->where('action', 'account.created_by_staff')->sole();

        expect(Hash::check(testStrongPassword(), $owner->password))->toBeTrue()
            ->and($created->after['sign_in_setup'])->toBe('set_by_staff')
            ->and(AuditLog::query()->where('action', 'password.set_by_staff')->exists())->toBeTrue()
            ->and(AuditLog::query()->get()->toJson())->not->toContain(testStrongPassword());

        Notification::assertNotSentTo($owner, ResetPassword::class);
    });

    it('refuses a password that is not confirmed, and creates nothing', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->post(route('admin.accounts.store'), [
                'name' => 'Rahim Uddin',
                'business_name' => 'Rahim Traders',
                'email' => 'rahim@example.com',
                'mobile' => '+8801712345678',
                'reason' => 'Walk-in customer.',
                'password_mode' => 'set',
                'password' => testStrongPassword(),
                'password_confirmation' => 'something-else',
            ])
            ->assertSessionHasErrors('password');

        expect(BusinessAccount::query()->where('name', 'Rahim Traders')->exists())->toBeFalse();
    });
});
