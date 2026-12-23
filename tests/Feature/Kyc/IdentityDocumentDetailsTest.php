<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycRequirementSlot;
use App\Domain\Kyc\Models\KycSubmissionField;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycField;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The identity documents ask for their number and dates beside their pictures,
 * the same for Partners and Vendors, and a date is picked from Banij's own
 * calendar and kept one way (Project Owner, 2026-12-23; D106).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');
    Notification::fake();
    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * A switched-on default set for one side, built and published as the builder
 * does, with the given identity documents.
 *
 * @param  array<int, array<string, mixed>>|null  $identity
 */
function identityDetailsSet(KycAudience $audience, User $by, ?array $identity = null): KycBatch
{
    $batch = KycBatch::create([
        'key' => 'identity_details_'.$audience->value,
        'name' => 'Identity details '.$audience->value,
        'audience' => $audience,
        'is_active' => true,
        'is_default' => true,
        'selfie_mode' => 'disabled',
    ]);

    app(SaveKycBatchStructure::class)->handle($batch, [[
        'name' => 'Identity Verification',
        'rule' => 'any',
        'required' => true,
        'requirements' => $identity ?? IdentityDocuments::options(),
    ]], $by);
    app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);

    return $batch->refresh();
}

/**
 * The keys of one document's item in a set's newest version, by their names.
 *
 * @return array{0: string, 1: string}
 */
function identityDetailsKeys(KycBatch $batch, string $document, string $label): array
{
    foreach ($batch->latestVersion()->definition['groups'][0]['requirements'] as $requirement) {
        foreach ($requirement['slots'] as $slot) {
            if ($requirement['name'] === $document && $slot['label'] === $label) {
                return [$requirement['key'], $slot['key']];
            }
        }
    }

    throw new RuntimeException("No {$document} › {$label}");
}

/** What a set's newest version asks of each identity document: label => format. */
function identityDetailsAsked(KycBatch $batch): array
{
    $asked = [];

    foreach ($batch->latestVersion()->definition['groups'][0]['requirements'] as $document) {
        foreach ($document['slots'] as $slot) {
            $asked[$document['name']][$slot['label']] = $slot['evidence'] === 'value' ? ($slot['format'] ?? 'text') : $slot['evidence'];
        }
    }

    return $asked;
}

it('asks each identity document for its number and dates, the same for Partners and Vendors', function () {
    $partners = identityDetailsSet(KycAudience::Account, $this->superAdmin);
    $vendors = identityDetailsSet(KycAudience::Supplier, $this->superAdmin);

    expect(identityDetailsAsked($partners))->toBe([
        'National ID' => ['Front image' => 'image', 'Back image' => 'image', 'National ID number' => 'text', 'Date of birth' => 'date'],
        'Passport' => ['Bio page image/PDF' => 'file', 'Passport number' => 'text', 'Date of birth' => 'date', 'Issue date' => 'date', 'Expiry date' => 'date'],
        'Driving Licence' => ['Front image' => 'image', 'Back image' => 'image', 'Licence number' => 'text', 'Date of birth' => 'date', 'Issue date' => 'date', 'Expiry date' => 'date'],
    ])->and(identityDetailsAsked($vendors))->toBe(identityDetailsAsked($partners));
});

it('keeps a date one way, shows it as a date, and refuses what is not one', function () {
    [$requirement, $slot] = identityDetailsKeys(identityDetailsSet(KycAudience::Account, $this->superAdmin), 'National ID', 'Date of birth');
    $applicant = testPaidOnboardingAccount(AccountStatus::KycPending)->owner;
    $this->actingAs($applicant)->get(route('kyc.create'));

    // As Banij's date box sends it, and as a person types one.
    $this->actingAs($applicant)
        ->post(route('kyc.evidence.value'), ['requirement' => $requirement, 'slot' => $slot, 'value' => '25/03/1990'])
        ->assertSessionHasNoErrors();

    expect(KycSubmissionField::query()->sole()->value)->toBe('1990-03-25');

    $this->actingAs($applicant)->get(route('kyc.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('batch.groups.0.options.0.slots.3.format', 'date')
            ->where('batch.groups.0.options.0.slots.3.current.value_preview', '25 Mar 1990')
            ->where('batch.groups.0.options.0.slots.3.current.date', '1990-03-25')
            // The number stays text, and masked.
            ->where('batch.groups.0.options.0.slots.2.format', 'text'));

    foreach (['31/02/1990', 'tomorrow', '1990-3-25', '1850-01-01'] as $notADate) {
        $this->actingAs($applicant)
            ->post(route('kyc.evidence.value'), ['requirement' => $requirement, 'slot' => $slot, 'value' => $notADate])
            ->assertSessionHasErrors();
    }

    expect(KycSubmissionField::query()->sole()->value)->toBe('1990-03-25');
});

it('keeps a Vendor\'s date the same way', function () {
    [$requirement, $slot] = identityDetailsKeys(identityDetailsSet(KycAudience::Supplier, $this->superAdmin), 'Passport', 'Expiry date');
    supplierTestSignIn(Supplier::factory()->kycPending()->create());
    $this->get(route('supplier.kyc.create'));

    $this->post(route('supplier.kyc.evidence.value'), ['requirement' => $requirement, 'slot' => $slot, 'value' => '2031-07-09'])
        ->assertSessionHasNoErrors();

    expect(SupplierKycField::query()->sole()->value)->toBe('2031-07-09');
});

it('lets staff ask for a date in the builder, and leaves every text answer\'s published version as it was', function () {
    $batch = identityDetailsSet(KycAudience::Account, $this->superAdmin, [[
        'name' => 'National ID',
        'required' => true,
        'slots' => [
            ['label' => 'National ID number', 'evidence' => 'value', 'required' => true, 'sensitive' => true],
            ['label' => 'Date of birth', 'evidence' => 'value', 'required' => true, 'format' => 'date'],
        ],
    ]]);

    expect(KycRequirementSlot::query()->where('label', 'Date of birth')->sole()->value_format)->toBe('date')
        ->and(KycRequirementSlot::query()->where('label', 'National ID number')->sole()->value_format)->toBeNull();

    $slots = $batch->latestVersion()->definition['groups'][0]['requirements'][0]['slots'];

    // Only a date says what it is: a set of text answers published before
    // dates existed reads exactly as it was, so nothing waits to be published.
    expect($slots[1]['format'])->toBe('date')
        ->and($slots[0])->not->toHaveKey('format')
        ->and(app(PublishKycBatchVersion::class)->hasUnpublishedChanges($batch))->toBeFalse();
});

it('offers staff a document\'s usual details in one click, in both languages (owner, 2026-12-23)', function () {
    $batch = identityDetailsSet(KycAudience::Account, $this->superAdmin);

    $this->actingAs($this->superAdmin)->get(route('admin.kyc.batch-builder.edit', $batch))
        ->assertInertia(fn (Assert $page) => $page
            ->has('options.slot_presets', 5)
            ->where('options.slot_presets.0.key', 'number')
            ->where('options.slot_presets.0.sensitive', true)
            ->where('options.slot_presets.4.label', 'Expiry date')
            ->where('options.slot_presets.4.label_bn', 'মেয়াদ শেষের তারিখ')
            ->where('options.slot_presets.4.format', 'date'));
});

describe('kyc:identity-documents', function () {
    /** The documents as sets were before (D106): pictures only, staff's own spelling. */
    function identityDetailsOldDocuments(): array
    {
        $image = fn (string $label) => ['label' => $label, 'evidence' => 'image', 'required' => true];

        return [
            ['name' => 'National ID', 'required' => true, 'slots' => [$image('Front image'), $image('Back image')]],
            ['name' => 'Passport', 'required' => true, 'slots' => [['label' => 'Bio page image/PDF', 'evidence' => 'file', 'required' => true]]],
            ['name' => 'Driving License', 'required' => true, 'slots' => [
                $image('Front image'), $image('Back image'),
                // Staff had already asked for this one, as text.
                ['label' => 'Expiry date', 'evidence' => 'value', 'required' => true],
            ]],
        ];
    }

    it('says what each set lacks and changes nothing, then adds it and publishes both sides alike', function () {
        $partners = identityDetailsSet(KycAudience::Account, $this->superAdmin, identityDetailsOldDocuments());
        $vendors = identityDetailsSet(KycAudience::Supplier, $this->superAdmin, identityDetailsOldDocuments());

        $this->artisan('kyc:identity-documents')
            ->expectsOutputToContain('National ID: add National ID number, Date of birth')
            ->expectsOutputToContain('Driving License: add Licence number, Date of birth, Issue date; ask as a date: Expiry date')
            ->expectsOutputToContain('Would be published as version 2. Nothing was changed.')
            ->assertSuccessful();

        expect($partners->refresh()->published_version)->toBe(1);

        $this->artisan('kyc:identity-documents --apply')->assertSuccessful();

        expect($partners->refresh()->published_version)->toBe(2)
            ->and($vendors->refresh()->published_version)->toBe(2)
            ->and(identityDetailsAsked($vendors))->toBe(identityDetailsAsked($partners))
            ->and(identityDetailsAsked($partners)['Driving License'])->toBe([
                'Front image' => 'image', 'Back image' => 'image', 'Expiry date' => 'date',
                'Licence number' => 'text', 'Date of birth' => 'date', 'Issue date' => 'date',
            ]);

        // Done once: a repeat changes nothing.
        $this->artisan('kyc:identity-documents --apply')
            ->expectsOutputToContain('already ask for everything')
            ->assertSuccessful();

        expect($partners->refresh()->published_version)->toBe(2);
    });

    it('moves a verification not yet sent onto the new version, keeping what was given (owner, 2026-12-23)', function () {
        $set = identityDetailsSet(KycAudience::Account, $this->superAdmin, identityDetailsOldDocuments());
        $applicant = testPaidOnboardingAccount(AccountStatus::KycPending)->owner;
        $this->actingAs($applicant)->get(route('kyc.create'));
        [$nid, $front] = identityDetailsKeys($set, 'National ID', 'Front image');
        $this->actingAs($applicant)
            ->post(route('kyc.evidence.file'), ['requirement' => $nid, 'slot' => $front, 'file' => UploadedFile::fake()->image('front.jpg')->size(100)])
            ->assertSessionHasNoErrors();

        $this->artisan('kyc:identity-documents --apply')
            ->expectsOutputToContain('Moved 1 verification(s) not yet sent onto version 2')
            ->assertSuccessful();

        // The new number and date of birth are asked; the front already given stays.
        $this->actingAs($applicant)->get(route('kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.version', 2)
                ->has('batch.groups.0.options.0.slots', 4)
                ->where('batch.groups.0.options.0.slots.0.current.name', 'front.jpg'));
    });

    it('says National ID, never NID: an item named "NID number" is renamed, not asked twice (owner, 2026-12-23)', function () {
        $documents = identityDetailsOldDocuments();
        $documents[0]['slots'][] = ['label' => 'NID number', 'evidence' => 'value', 'required' => true, 'value_label' => 'NID number', 'sensitive' => true];
        $set = identityDetailsSet(KycAudience::Account, $this->superAdmin, $documents);

        $this->artisan('kyc:identity-documents')
            ->expectsOutputToContain('National ID: add Date of birth; rename: NID number')
            ->assertSuccessful();

        $this->artisan('kyc:identity-documents --apply')->assertSuccessful();

        expect(array_keys(identityDetailsAsked($set->refresh())['National ID']))
            ->toBe(['Front image', 'Back image', 'National ID number', 'Date of birth'])
            ->and(KycRequirementSlot::query()->where('label', 'like', '%NID%')->exists())->toBeFalse();
    });

    it('asks a trade licence for its expiry date, and the TIN and BIN for their numbers (owner, 2026-12-23)', function () {
        $batch = KycBatch::create([
            'key' => 'business_details', 'name' => 'Business details', 'audience' => KycAudience::Supplier,
            'is_active' => true, 'is_default' => true, 'selfie_mode' => 'disabled',
        ]);
        app(SaveKycBatchStructure::class)->handle($batch, [
            ['name' => 'Identity Verification', 'rule' => 'any', 'required' => true, 'requirements' => IdentityDocuments::options()],
            ['name' => 'Business Verification', 'rule' => 'all', 'required' => true, 'requirements' => [
                ['name' => 'Trade License', 'required' => true, 'slots' => [['label' => 'Licence copy', 'evidence' => 'file', 'required' => true]]],
                ['name' => 'TIN', 'required' => false, 'slots' => [['label' => 'TIN', 'evidence' => 'value', 'required' => true, 'value_label' => 'TIN']]],
                ['name' => 'BIN', 'required' => false, 'slots' => [['label' => 'BIN certificate', 'evidence' => 'file', 'required' => true]]],
            ]],
        ], $this->superAdmin);
        app(PublishKycBatchVersion::class)->handle($batch->refresh(), $this->superAdmin);

        $this->artisan('kyc:identity-documents')
            ->expectsOutputToContain('Trade License: add Trade licence number, Expiry date')
            ->expectsOutputToContain('TIN: rename: TIN')
            ->expectsOutputToContain('BIN: add BIN number')
            ->assertSuccessful();

        $this->artisan('kyc:identity-documents --apply')->assertSuccessful();

        $business = collect($batch->refresh()->latestVersion()->definition['groups'][1]['requirements'])
            ->mapWithKeys(fn (array $document) => [$document['name'] => array_map(fn (array $slot) => $slot['label'].':'.($slot['format'] ?? $slot['evidence']), $document['slots'])]);

        expect($business->all())->toBe([
            'Trade License' => ['Licence copy:file', 'Trade licence number:value', 'Expiry date:date'],
            'TIN' => ['TIN number:value'],
            'BIN' => ['BIN certificate:file', 'BIN number:value'],
        ]);
    });

    it('leaves a set alone while it holds changes nobody has published', function () {
        $partners = identityDetailsSet(KycAudience::Account, $this->superAdmin, identityDetailsOldDocuments());
        $partners->forceFill(['selfie_mode' => 'optional'])->save();

        expect(app(PublishKycBatchVersion::class)->hasUnpublishedChanges($partners))->toBeTrue();

        $this->artisan('kyc:identity-documents --apply')
            ->expectsOutputToContain('other changes nobody has published yet')
            ->assertFailed();

        expect($partners->refresh()->published_version)->toBe(1)
            ->and(app(BuildBatchDefinition::class)->handle($partners)['groups'][0]['requirements'][0]['slots'])->toHaveCount(2);
    });
});
