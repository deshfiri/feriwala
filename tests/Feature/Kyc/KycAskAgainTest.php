<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\EndSuspensionsThatRanOut;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Actions\AskForExpiredDocuments;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycBatchGroupRequirement;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Actions\ApproveSupplierKyc;
use App\Domain\Supplier\Actions\RequestSupplierKycCorrection;
use App\Domain\Supplier\Actions\SubmitSupplierKyc;
use App\Domain\Supplier\Actions\SuspendSupplier;
use App\Domain\Supplier\Actions\SweepSupplierKycDeadlines;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycEvidenceReview;
use App\Domain\Supplier\Queries\SupplierKycRestrictions;
use App\Models\User;
use App\Notifications\Kyc\KycUpdateRequested;
use App\Notifications\Supplier\SupplierKycDeadlineApproaching;
use App\Notifications\Supplier\SupplierKycDeadlineMissed;
use App\Notifications\Supplier\SupplierKycUpdateRequested;
use App\Notifications\Supplier\SupplierReverificationRejected;
use App\Notifications\Supplier\SupplierReverificationSubmitted;
use App\Notifications\Supplier\SupplierReverified;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A verified account is asked again for what it was not verified with once
 * that becomes required, and an active Vendor is asked again once a document
 * they were verified with expires, as a partner is. Either way the account
 * keeps trading while it answers (Project Owner, 2026-12-23; D114).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * A switched-on default set: Identity (a choice of documents) and Business
 * (a trade licence and a TIN), Business required or not.
 */
function reverifySet(KycAudience $audience, User $by, bool $businessRequired, bool $tinRequired = true): KycBatch
{
    $batch = KycBatch::query()->where('key', 'reverify_'.$audience->value)->first() ?? KycBatch::create([
        'key' => 'reverify_'.$audience->value,
        'name' => 'Reverify '.$audience->value,
        'audience' => $audience,
        'is_active' => true,
        'is_default' => true,
        'selfie_mode' => 'disabled',
    ]);

    $structure = [
        ['name' => 'Identity Verification', 'rule' => 'any', 'required' => true, 'requirements' => IdentityDocuments::options()],
        ['name' => 'Business Verification', 'rule' => 'all', 'required' => $businessRequired, 'requirements' => [
            ['name' => IdentityDocuments::TRADE_LICENCE, 'required' => true, 'slots' => IdentityDocuments::slots(IdentityDocuments::TRADE_LICENCE)],
            ['name' => IdentityDocuments::TIN, 'required' => $tinRequired, 'slots' => IdentityDocuments::slots(IdentityDocuments::TIN)],
        ]],
    ];

    // Built once; later calls change only what is required, as staff do in
    // the builder, so every key stays.
    if ($batch->wasRecentlyCreated) {
        app(SaveKycBatchStructure::class)->handle($batch, $structure, $by);
    } else {
        KycBatchGroup::query()->where('kyc_batch_id', $batch->id)->where('name', 'Business Verification')->update(['is_required' => $businessRequired]);
        KycBatchGroupRequirement::query()
            ->where('kyc_document_type_id', KycDocumentType::query()->where('kyc_batch_id', $batch->id)->where('name', IdentityDocuments::TIN)->value('id'))
            ->update(['is_required' => $tinRequired]);
    }

    app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);

    return $batch->refresh();
}

/**
 * @return array{identity: array<string, mixed>, business: array<string, mixed>, passport: array<string, mixed>, licence: array<string, mixed>, tin: array<string, mixed>}
 */
function reverifyParts(KycBatch $batch): array
{
    $groups = $batch->latestVersion()->definition['groups'];

    return [
        'identity' => $groups[0],
        'business' => $groups[1],
        'passport' => collect($groups[0]['requirements'])->firstWhere('name', 'Passport'),
        'licence' => $groups[1]['requirements'][0],
        'tin' => $groups[1]['requirements'][1],
    ];
}

/** The key of a document's slot, by its label. */
function reverifySlot(array $requirement, string $label): string
{
    return collect($requirement['slots'])->firstWhere('label', $label)['key'];
}

/**
 * A trading partner verified on the set, with a passport (expiring on the day
 * given) and, when asked, a trade licence (expiring on another).
 */
function reverifyPartner(KycBatch $batch, string $passportExpires = '2030-01-01', ?string $licenceExpires = null, bool $tin = false): BusinessAccount
{
    $parts = reverifyParts($batch);
    $account = testBusinessAccount(AccountStatus::Active);
    $selections = [$parts['identity']['key'] => [$parts['passport']['key']]];

    $round = KycSubmission::query()->create([
        'business_account_id' => $account->id,
        'status' => KycStatus::Approved,
        'round' => 1,
        'purpose' => KycRoundPurpose::Onboarding,
        'kyc_batch_id' => $batch->id,
        'kyc_batch_version_id' => $batch->latestVersion()->id,
        'selections' => $selections,
        'submitted_at' => CarbonImmutable::parse('2026-05-31'),
        'reviewed_at' => CarbonImmutable::parse('2026-06-01'),
    ]);

    $value = fn (array $requirement, string $label, string $text) => $round->fields()->create([
        'kyc_document_type_id' => KycDocumentType::query()->where('key', $requirement['key'])->value('id'),
        'slot_key' => reverifySlot($requirement, $label),
        'value' => $text,
    ]);

    $value($parts['passport'], 'Expiry date', $passportExpires);

    if ($licenceExpires !== null) {
        $value($parts['licence'], 'Trade licence number', 'TRAD-1');
        $value($parts['licence'], 'Expiry date', $licenceExpires);
    }

    if ($tin) {
        $value($parts['tin'], 'TIN number', '123456789012');
    }

    return $account;
}

/** An active Vendor verified on the set with a passport expiring on the day given. */
function reverifySupplier(KycBatch $batch, string $passportExpires = '2030-01-01'): Supplier
{
    $parts = reverifyParts($batch);
    $supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);

    $round = $supplier->kycSubmissions()->create([
        'round' => 1,
        'status' => SupplierKycStatus::Approved,
        'kyc_batch_id' => $batch->id,
        'kyc_batch_version_id' => $batch->latestVersion()->id,
        'selections' => [$parts['identity']['key'] => [$parts['passport']['key']]],
        'submitted_at' => CarbonImmutable::parse('2026-05-31'),
        'reviewed_at' => CarbonImmutable::parse('2026-06-01'),
    ]);
    $round->fields()->create([
        'key' => $parts['passport']['key'],
        'slot_key' => reverifySlot($parts['passport'], 'Expiry date'),
        'value' => $passportExpires,
    ]);

    return $supplier;
}

describe('a document made required', function () {
    it('asks verified partners who were never asked for it, and nobody who gave it', function () {
        $batch = reverifySet(KycAudience::Account, $this->staff, businessRequired: false);
        $without = reverifyPartner($batch);
        $with = reverifyPartner($batch, licenceExpires: '2030-01-01', tin: true);

        // Business becomes required: the trade licence and TIN with it.
        reverifySet(KycAudience::Account, $this->staff, businessRequired: true);

        $asked = $without->kycSubmissions()->latest('round')->first();
        $parts = reverifyParts($batch->refresh());

        expect($asked->round)->toBe(2)
            ->and($asked->status)->toBe(KycStatus::Draft)
            ->and($asked->purpose)->toBe(KycRoundPurpose::Reverification)
            ->and($asked->requested_items['requirements'])->toEqualCanonicalizing([$parts['licence']['key'], $parts['tin']['key']])
            ->and($asked->request_instructions)->toContain('Business Verification is now required.')
            ->and($without->refresh()->status)->toBe(AccountStatus::Active);
        Notification::assertSentTo($without->owner, KycUpdateRequested::class);

        // The one who gave both, though they were optional, is left alone.
        expect($with->kycSubmissions()->count())->toBe(1);
    });

    it('asks for the whole section when a document in it is made required', function () {
        $batch = reverifySet(KycAudience::Account, $this->staff, businessRequired: true, tinRequired: false);
        $account = reverifyPartner($batch, licenceExpires: '2030-01-01');

        reverifySet(KycAudience::Account, $this->staff, businessRequired: true, tinRequired: true);

        $asked = $account->kycSubmissions()->latest('round')->first();
        $parts = reverifyParts($batch->refresh());

        // Business is one verification (Project Owner, 2026-12-23).
        expect($asked->requested_items['requirements'])->toBe([$parts['licence']['key'], $parts['tin']['key']])
            ->and($asked->request_instructions)->toContain('TIN is now required.');
    });

    it('asks nobody when Settings → KYC has it switched off', function () {
        $batch = reverifySet(KycAudience::Account, $this->staff, businessRequired: false);
        $account = reverifyPartner($batch);

        $this->actingAs($this->staff)
            ->put(route('admin.kyc.settings.newly-required'), ['newly_required' => 0])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->get(route('admin.kyc.settings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.newly_required', false));

        reverifySet(KycAudience::Account, $this->staff, businessRequired: true);

        expect($account->kycSubmissions()->count())->toBe(1);
    });

    it('asks a verified Vendor too, who stays active', function () {
        $batch = reverifySet(KycAudience::Supplier, $this->staff, businessRequired: false);
        $supplier = reverifySupplier($batch);

        reverifySet(KycAudience::Supplier, $this->staff, businessRequired: true);

        $asked = $supplier->kycSubmissions()->first();

        expect($asked->round)->toBe(2)
            ->and($asked->isReverification())->toBeTrue()
            ->and($asked->status)->toBe(SupplierKycStatus::Draft)
            ->and($supplier->refresh()->status)->toBe(SupplierStatus::Approved);
        Notification::assertSentTo($supplier, SupplierKycUpdateRequested::class);
    });
});

describe('an expired document', function () {
    it('asks for a trade licence on its own, and keeps watching it after Identity was sent again', function () {
        $batch = reverifySet(KycAudience::Account, $this->staff, businessRequired: true);
        $account = reverifyPartner($batch, passportExpires: '2027-01-10', licenceExpires: '2027-03-01', tin: true);

        // The passport first: Identity is asked for again, and approved.
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-10')))->toBe(1);

        $identity = $account->kycSubmissions()->latest('round')->first();
        $parts = reverifyParts($batch->refresh());

        expect($identity->requested_items['requirements'])->toContain($parts['passport']['key'])
            ->and($identity->requested_items['requirements'])->not->toContain($parts['licence']['key']);

        $identity->forceFill(['status' => KycStatus::Approved, 'reviewed_at' => CarbonImmutable::parse('2027-01-20')])->save();
        $identity->fields()->create([
            'kyc_document_type_id' => KycDocumentType::query()->where('key', $parts['passport']['key'])->value('id'),
            'slot_key' => reverifySlot($parts['passport'], 'Expiry date'),
            'value' => '2035-01-01',
        ]);

        // The trade licence from when they joined is still watched.
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-03-01')))->toBe(1);

        $licence = $account->kycSubmissions()->latest('round')->first();

        expect($licence->round)->toBe(3)
            ->and($licence->requested_items['requirements'])->toBe([$parts['licence']['key'], $parts['tin']['key']])
            ->and($licence->request_instructions)->toContain('Trade Licence');
    });

    it('asks an active Vendor to verify Identity again once their passport expires, once', function () {
        $batch = reverifySet(KycAudience::Supplier, $this->staff, businessRequired: false);
        $supplier = reverifySupplier($batch, passportExpires: '2027-01-10');

        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-09')))->toBe(0)
            ->and(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-10')))->toBe(1)
            ->and(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-11')))->toBe(0);

        $asked = $supplier->kycSubmissions()->first();

        expect($asked->isReverification())->toBeTrue()
            ->and($asked->request_instructions)->toContain('Passport')
            ->and($supplier->refresh()->status)->toBe(SupplierStatus::Approved);
        Notification::assertSentTo($supplier, SupplierKycUpdateRequested::class);

        // Their page says what Banij asked, above the form.
        supplierTestSignIn($supplier);
        $this->get(route('supplier.kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/kyc/index')
                ->where('verify_again.instructions', $asked->request_instructions)
                ->where('round.is_editable', true));
    });
});

describe('a Vendor verifying again', function () {
    beforeEach(function () {
        $this->batch = reverifySet(KycAudience::Supplier, $this->staff, businessRequired: false);
        $this->supplier = reverifySupplier($this->batch, passportExpires: '2027-01-10');
        app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-10'));
        $this->round = $this->supplier->kycSubmissions()->first();

        // Asked only for their TIN, sent and judged as given.
        $this->tin = reverifyParts($this->batch)['tin'];
        $this->round->forceFill([
            'requested_items' => ['requirements' => [$this->tin['key']], 'selfie' => false],
            'status' => SupplierKycStatus::UnderReview,
            'submitted_at' => now(),
        ])->save();
        $this->answer = fn (string $verdict) => SupplierKycEvidenceReview::query()->create([
            'supplier_kyc_submission_id' => $this->round->id,
            'requirement_key' => $this->tin['key'],
            'slot_key' => reverifySlot($this->tin, 'TIN number'),
            'evidence_ref' => KycEvidenceItem::refForField($this->round->fields()->create([
                'key' => $this->tin['key'],
                'slot_key' => reverifySlot($this->tin, 'TIN number'),
                'value' => '123456789012',
            ])->id),
            'status' => $verdict,
            'note' => $verdict === 'rejected' ? 'Unreadable' : null,
            'reviewed_by' => $this->staff->id,
        ]);
    });

    it('has it approved by approving its last section, staying active', function () {
        ($this->answer)('accepted');

        $this->actingAs($this->staff)->get(route('admin.suppliers.kyc.review', $this->supplier))
            ->assertInertia(fn (Assert $page) => $page
                ->where('round.awaits_review', true)
                ->where('round.is_reverification', true)
                ->where('round.can_reject', true));

        // The section on its own, as for a Partner: the last one approves it.
        $this->actingAs($this->staff)
            ->post(route('admin.suppliers.kyc.section', $this->supplier), ['section' => reverifyParts($this->batch)['business']['key'], 'outcome' => 'approve'])
            ->assertSessionHasNoErrors();

        expect($this->round->refresh()->status)->toBe(SupplierKycStatus::Approved)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
        Notification::assertSentTo($this->supplier, SupplierReverified::class);
    });

    it('is rejected while staying active, and is given again with what was accepted', function () {
        ($this->answer)('accepted');

        $this->actingAs($this->staff)
            ->post(route('admin.suppliers.rejection.store', $this->supplier), ['reason' => 'Not the business we know', 'note' => 'Send your own TIN.'])
            ->assertSessionHasNoErrors();

        expect($this->round->refresh()->status)->toBe(SupplierKycStatus::Rejected)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
        Notification::assertSentTo($this->supplier, SupplierReverificationRejected::class);

        // Opening their page gives them the same request again, with staff's note.
        supplierTestSignIn($this->supplier);
        $this->get(route('supplier.kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('round.is_editable', true)
                ->where('round.decision_note', 'Send your own TIN.')
                ->where('verify_again.instructions', $this->round->request_instructions));

        $next = $this->supplier->kycSubmissions()->first();

        expect($next->round)->toBe($this->round->round + 1)
            ->and($next->isReverification())->toBeTrue()
            ->and($next->requested_items)->toBe($this->round->requested_items)
            ->and($next->fields()->count())->toBe(1);
    });

    it('is sent back without leaving the active state', function () {
        ($this->answer)('rejected');

        app(RequestSupplierKycCorrection::class)->handle($this->round, $this->staff->id, 'Send a clearer bio page.');

        expect($this->round->refresh()->status)->toBe(SupplierKycStatus::CorrectionRequired)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
    });

    it('sends it without leaving the active state', function () {
        $this->round->forceFill(['status' => SupplierKycStatus::Draft, 'submitted_at' => null])->save();
        ($this->answer)('accepted');

        app(SubmitSupplierKyc::class)->handle($this->supplier);

        expect($this->round->refresh()->status)->toBe(SupplierKycStatus::UnderReview)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
        Notification::assertSentTo($this->supplier, SupplierReverificationSubmitted::class);
    });

    it('sends it while suspended for missing the deadline, and stays suspended until it is approved (D147)', function () {
        $this->round->forceFill(['status' => SupplierKycStatus::Draft, 'submitted_at' => null])->save();
        ($this->answer)('accepted');
        $this->supplier->forceFill(['status' => SupplierStatus::Suspended])->save();

        app(SubmitSupplierKyc::class)->handle($this->supplier);

        expect($this->round->refresh()->status)->toBe(SupplierKycStatus::UnderReview)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Suspended);
    });

    it('is listed for staff as waiting once sent', function () {
        $this->actingAs($this->staff)
            ->get(route('admin.suppliers.index', ['status' => 'in_review']))
            ->assertInertia(fn (Assert $page) => $page->where('suppliers.data.0.id', $this->supplier->public_id));
    });
});

describe('staff asking a Vendor by hand', function () {
    beforeEach(function () {
        $this->batch = reverifySet(KycAudience::Supplier, $this->staff, businessRequired: true);
        $this->supplier = reverifySupplier($this->batch);
    });

    it('is offered on the Vendor\'s Manage KYC page, a section as one', function () {
        $this->actingAs($this->staff)->get(route('admin.suppliers.kyc.manage', $this->supplier->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('verify_again.form_url', route('admin.suppliers.kyc-update', $this->supplier->public_id))
                ->where('verify_again.batches.0.items.0.key', 'group:'.reverifyParts($this->batch)['identity']['key'])
                ->where('verify_again.batches.0.items.1.key', 'group:'.reverifyParts($this->batch)['business']['key'])
                ->has('verify_again.batches.0.items', 2)
                ->has('verify_again.consequences', 4));
    });

    it('asks for the section chosen, by the date given, holding what staff chose', function () {
        $business = reverifyParts($this->batch)['business'];

        $this->actingAs($this->staff)->post(route('admin.suppliers.kyc-update', $this->supplier->public_id), [
            'reason' => 'Licence renewed',
            'instructions' => 'Please send your new trade licence.',
            'items' => ['group:'.$business['key']],
            'deadline' => now()->addDays(10)->toDateString(),
            'consequences' => ['block_withdrawals', 'block_publishing'],
        ])->assertSessionHasNoErrors();

        $round = $this->supplier->kycSubmissions()->first();

        expect($round->isReverification())->toBeTrue()
            ->and($round->requested_by)->toBe($this->staff->id)
            ->and($round->deadline_at?->toDateString())->toBe(now()->addDays(10)->toDateString())
            ->and($round->requested_items['requirements'])->toBe(array_column($business['requirements'], 'key'))
            ->and(app(SupplierKycRestrictions::class)->blocksWithdrawals($this->supplier))->toBeTrue()
            ->and(app(SupplierKycRestrictions::class)->blocksListings($this->supplier))->toBeTrue()
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
    });

    it('refuses a restriction a Vendor cannot be given', function () {
        $this->actingAs($this->staff)->post(route('admin.suppliers.kyc-update', $this->supplier->public_id), [
            'reason' => 'Periodic', 'instructions' => 'Please update.', 'deadline' => now()->addDays(5)->toDateString(),
            'consequences' => ['block_new_orders'],
        ])->assertSessionHasErrors('consequences.0');

        expect($this->supplier->kycSubmissions()->count())->toBe(1);
    });
});

describe('a Vendor\'s deadline', function () {
    beforeEach(function () {
        $settings = app(SettingsRepository::class);
        $settings->define(KycDeadlines::DAYS, 'kyc', SettingType::Integer, 14);
        $settings->define(KycDeadlines::WARN_DAYS, 'kyc', SettingType::Integer, 3);
        $settings->define(KycDeadlines::RESTRICTS_ACTIVE, 'kyc', SettingType::Boolean, true);

        $this->batch = reverifySet(KycAudience::Supplier, $this->staff, businessRequired: false);
        $this->supplier = reverifySupplier($this->batch, passportExpires: '2027-01-10');
        app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-10'));
        $this->round = $this->supplier->kycSubmissions()->first();
    });

    it('keeps a Vendor suspended for a period from opening by itself (D149)', function () {
        $this->travelTo($this->round->deadline_at->addDay());
        app(SuspendSupplier::class)->handle($this->supplier->refresh(), $this->staff->id, 'Investigating.', until: CarbonImmutable::now()->addDay());

        expect(app(SweepSupplierKycDeadlines::class)->handle()['enforced'])->toBe(1)
            ->and($this->supplier->refresh()->suspended_until)->toBeNull();

        $this->travel(2)->days();
        app(EndSuspensionsThatRanOut::class)->sweep();
        expect($this->supplier->refresh()->status)->toBe(SupplierStatus::Suspended);
    });

    it('is given the usual time, reminded once, then suspended until it is approved, as a Partner is restricted', function () {
        expect($this->round->deadline_at)->not->toBeNull();

        $this->travelTo($this->round->deadline_at->subDays(2));
        expect(app(SweepSupplierKycDeadlines::class)->handle())->toBe(['warned' => 1, 'enforced' => 0])
            ->and(app(SweepSupplierKycDeadlines::class)->handle())->toBe(['warned' => 0, 'enforced' => 0]);
        Notification::assertSentTo($this->supplier, SupplierKycDeadlineApproaching::class);

        $this->travelTo($this->round->deadline_at->addDay());
        expect(app(SweepSupplierKycDeadlines::class)->handle()['enforced'])->toBe(1)
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::Suspended)
            ->and(app(SweepSupplierKycDeadlines::class)->handle()['enforced'])->toBe(0);
        Notification::assertSentTo($this->supplier, SupplierKycDeadlineMissed::class);

        // Sent and approved: the suspension Banij made is lifted.
        $this->round->forceFill(['requested_items' => ['requirements' => [reverifyParts($this->batch)['tin']['key']], 'selfie' => false], 'status' => SupplierKycStatus::UnderReview, 'submitted_at' => now()])->save();
        $tin = reverifyParts($this->batch)['tin'];
        SupplierKycEvidenceReview::query()->create([
            'supplier_kyc_submission_id' => $this->round->id,
            'requirement_key' => $tin['key'],
            'slot_key' => reverifySlot($tin, 'TIN number'),
            'evidence_ref' => KycEvidenceItem::refForField($this->round->fields()->create([
                'key' => $tin['key'], 'slot_key' => reverifySlot($tin, 'TIN number'), 'value' => '123456789012',
            ])->id),
            'status' => 'accepted',
            'reviewed_by' => $this->staff->id,
        ]);

        app(ApproveSupplierKyc::class)->handle($this->round->refresh(), $this->staff->id);

        expect($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);
    });
});
