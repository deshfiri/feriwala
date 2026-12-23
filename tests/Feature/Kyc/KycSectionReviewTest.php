<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\EvaluateActivationReadiness;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Models\User;
use App\Notifications\Account\KycResubmissionRequested;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Identity Verification and Business Verification are each sent and reviewed
 * on their own; the account moves on once every required section is approved
 * (Project Owner, 2026-12-23; D110).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** A switched-on default set: Identity (a passport) and Business (a TIN, and an optional licence). */
function sectionReviewSet(KycAudience $audience, User $by): KycBatch
{
    $batch = KycBatch::create([
        'key' => 'section_review_'.$audience->value,
        'name' => 'Section review '.$audience->value,
        'audience' => $audience,
        'is_active' => true,
        'is_default' => true,
        'selfie_mode' => 'disabled',
    ]);

    app(SaveKycBatchStructure::class)->handle($batch, [
        [
            'name' => 'Identity Verification',
            'rule' => 'any',
            'required' => true,
            'requirements' => [[
                'name' => 'Passport',
                'required' => true,
                'slots' => [
                    ['label' => 'Bio page', 'evidence' => 'image', 'required' => true],
                    ['label' => 'Passport number', 'evidence' => 'value', 'required' => true, 'sensitive' => true],
                ],
            ]],
        ],
        [
            'name' => 'Business Verification',
            'rule' => 'all',
            'required' => true,
            'requirements' => [
                ['name' => 'TIN', 'required' => true, 'slots' => [['label' => 'TIN number', 'evidence' => 'value', 'required' => true]]],
                ['name' => 'Trade licence', 'required' => false, 'slots' => [['label' => 'Licence', 'evidence' => 'image', 'required' => true]]],
            ],
        ],
    ], $by);
    app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);

    return $batch->refresh();
}

/**
 * The keys the round uses: sections, and each document with its slots.
 *
 * @return array{identity: string, business: string, passport: string, bio: string, number: string, tin: string, tin_number: string, licence: string, licence_image: string}
 */
function sectionReviewKeys(KycBatch $batch): array
{
    $groups = $batch->latestVersion()->definition['groups'];
    $passport = $groups[0]['requirements'][0];
    $tin = $groups[1]['requirements'][0];
    $licence = $groups[1]['requirements'][1];

    return [
        'identity' => $groups[0]['key'],
        'business' => $groups[1]['key'],
        'passport' => $passport['key'],
        'bio' => $passport['slots'][0]['key'],
        'number' => $passport['slots'][1]['key'],
        'tin' => $tin['key'],
        'tin_number' => $tin['slots'][0]['key'],
        'licence' => $licence['key'],
        'licence_image' => $licence['slots'][0]['key'],
    ];
}

/** Everything the Identity section asks for, posted to a set of evidence routes. */
function sectionReviewIdentity(mixed $test, array $keys, string $file, string $value): void
{
    $test->post(route($file), ['requirement' => $keys['passport'], 'slot' => $keys['bio'], 'file' => UploadedFile::fake()->image('bio.jpg')->size(100)])->assertSessionHasNoErrors();
    $test->post(route($value), ['requirement' => $keys['passport'], 'slot' => $keys['number'], 'value' => 'A1234567'])->assertSessionHasNoErrors();
}

describe('a Partner', function () {
    beforeEach(function () {
        $this->keys = sectionReviewKeys(sectionReviewSet(KycAudience::Account, $this->staff));
        $this->account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $this->applicant = $this->account->owner;

        $this->actingAs($this->applicant)->get(route('kyc.create'));
    });

    it('sends Identity on its own: locked to them, waiting for staff, the round and the account still being filled in', function () {
        $this->actingAs($this->applicant)
            ->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['business']])
            ->assertSessionHasErrors('submission');

        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');

        $this->actingAs($this->applicant)
            ->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['identity']])
            ->assertSessionHasNoErrors();

        $round = KycSubmission::query()->sole();

        expect($round->status)->toBe(KycStatus::Draft)
            ->and($round->section_waiting_at)->not->toBeNull()
            ->and($this->account->refresh()->status)->toBe(AccountStatus::KycPending)
            ->and(StaffQueue::Kyc->waiting()->count())->toBe(1);

        // Identity is with staff; Business is still theirs to fill in.
        $this->actingAs($this->applicant)
            ->post(route('kyc.evidence.value'), ['requirement' => $this->keys['passport'], 'slot' => $this->keys['number'], 'value' => 'B7654321'])
            ->assertSessionHasErrors();
        $this->actingAs($this->applicant)
            ->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->applicant)->get(route('kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.groups.0.section.status', 'submitted')
                ->where('batch.groups.0.section.editable', false)
                ->where('batch.groups.1.section.status', 'open')
                ->where('batch.groups.1.section.missing', []));

        // Staff find it in their list.
        $this->actingAs($this->staff)->get(route('admin.kyc.index'))
            ->assertInertia(fn (Assert $page) => $page->has('submissions.data', 1));
    });

    it('lets staff approve Identity while Business is filled in, and approves the round once both are', function () {
        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['identity']]);
        $round = KycSubmission::query()->sole();

        // Not before every item in it is looked at.
        $this->actingAs($this->staff)
            ->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'approve'])
            ->assertSessionHasErrors('section');

        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $round->public_id), ['verdicts' => [
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'status' => 'accepted'],
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['number'], 'status' => 'accepted'],
        ]])->assertSessionHasNoErrors();

        $this->actingAs($this->staff)
            ->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'approve'])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::Draft)
            ->and($round->sections[$this->keys['identity']]['decision'])->toBe('approved')
            ->and($round->section_waiting_at)->toBeNull();

        // Business, sent: the round goes for review as before.
        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012']);
        $this->actingAs($this->applicant)
            ->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['business']])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::Submitted)
            ->and($this->account->refresh()->status)->toBe(AccountStatus::KycSubmitted);

        // The optional licence was never given and holds nothing up.
        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $round->public_id), ['verdicts' => [
            ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'status' => 'accepted'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)
            ->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['business'], 'outcome' => 'approve'])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::Approved);
    });

    it('sends Identity back on its own, with what to change, while Business is filled in', function () {
        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['identity']]);
        $round = KycSubmission::query()->sole();

        // Nothing rejected: nothing to say what to change.
        $this->actingAs($this->staff)
            ->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'send_back'])
            ->assertSessionHasErrors('section');

        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $round->public_id), ['verdicts' => [
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'status' => 'rejected', 'note' => 'The photo is blurred'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)
            ->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'send_back'])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::Draft)
            ->and($round->section_waiting_at)->toBeNull();
        Notification::assertSentTo($this->applicant, KycResubmissionRequested::class, fn ($sent) => str_contains($sent->feedback, 'The photo is blurred'));

        $this->actingAs($this->applicant)->get(route('kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.groups.0.section.status', 'open')
                ->where('batch.groups.0.section.sent_back', true)
                ->where('batch.groups.0.section.note', fn ($note) => str_contains($note, 'The photo is blurred')));

        // Replaced, it can be sent again.
        $this->actingAs($this->applicant)
            ->post(route('kyc.evidence.file'), ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'file' => UploadedFile::fake()->image('sharp.jpg')->size(100)])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->applicant)
            ->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['identity']])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->section_waiting_at)->not->toBeNull();
    });

    it('sends Business back once everything was sent, and keeps Identity approved in the round that follows', function () {
        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');
        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012']);
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1])->assertSessionHasNoErrors();
        $round = KycSubmission::query()->sole();

        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $round->public_id), ['verdicts' => [
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'status' => 'accepted'],
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['number'], 'status' => 'accepted'],
            ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'status' => 'rejected', 'note' => 'That is not a TIN'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['business'], 'outcome' => 'send_back'])->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::ResubmissionRequired);

        // The correction round: only Business is theirs to send again.
        $this->actingAs($this->applicant)->get(route('kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.groups.0.section.status', 'approved')
                ->where('batch.groups.1.section.status', 'open'));

        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '987654321098'])->assertSessionHasNoErrors();
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['business']])->assertSessionHasNoErrors();

        expect(KycSubmission::query()->latest('id')->first()->status)->toBe(KycStatus::Submitted);
    });

    it('still sends everything at once from an app that names no section', function () {
        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');
        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012']);

        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1])->assertSessionHasNoErrors();

        $round = KycSubmission::query()->sole();

        expect($round->status)->toBe(KycStatus::Submitted)
            ->and(array_column($round->sections, 'submitted_at'))->toHaveCount(2);
    });
});

describe('a Vendor', function () {
    beforeEach(function () {
        $this->keys = sectionReviewKeys(sectionReviewSet(KycAudience::Supplier, $this->staff));
        $this->supplier = supplierTestSignIn(Supplier::factory()->kycPending()->create());
        $this->get(route('supplier.kyc.create'));
    });

    it('sends Identity on its own, has it approved, then sends Business for review', function () {
        sectionReviewIdentity($this, $this->keys, 'supplier.kyc.evidence.file', 'supplier.kyc.evidence.value');
        $this->post(route('supplier.kyc.submit'), ['confirm' => 1, 'section' => $this->keys['identity']])->assertSessionHasNoErrors();

        $round = SupplierKycSubmission::query()->sole();

        expect($round->section_waiting_at)->not->toBeNull()
            ->and($this->supplier->refresh()->status)->toBe(SupplierStatus::KycPending)
            ->and(StaffQueue::SupplierKyc->waiting()->count())->toBe(1);

        $this->actingAs($this->staff, 'web')->post(route('admin.suppliers.kyc.evidence-review', $this->supplier), ['verdicts' => [
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'status' => 'accepted'],
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['number'], 'status' => 'accepted'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff, 'web')
            ->post(route('admin.suppliers.kyc.section', $this->supplier), ['section' => $this->keys['identity'], 'outcome' => 'approve'])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->sections[$this->keys['identity']]['decision'])->toBe('approved');

        $this->post(route('supplier.kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012']);
        $this->post(route('supplier.kyc.submit'), ['confirm' => 1, 'section' => $this->keys['business']])->assertSessionHasNoErrors();

        expect($this->supplier->refresh()->status)->toBe(SupplierStatus::UnderReview);
    });
});

describe('a document sent back from the activation gate (D117, D120)', function () {
    beforeEach(function () {
        $this->keys = sectionReviewKeys(sectionReviewSet(KycAudience::Account, $this->staff));
        $this->account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $this->applicant = $this->account->owner;

        $this->actingAs($this->applicant)->get(route('kyc.create'));
    });

    it('asks again for only the document Banij names, keeps every other one approved, and comes back to the queue once it is approved again', function () {
        // Both parts sent and approved, Business with a TIN and a trade licence: the verification is approved.
        sectionReviewIdentity($this->actingAs($this->applicant), $this->keys, 'kyc.evidence.file', 'kyc.evidence.value');
        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '123456789012']);
        $this->actingAs($this->applicant)->post(route('kyc.evidence.file'), ['requirement' => $this->keys['licence'], 'slot' => $this->keys['licence_image'], 'file' => UploadedFile::fake()->image('licence.jpg')->size(100)])->assertSessionHasNoErrors();
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1])->assertSessionHasNoErrors();
        $round = KycSubmission::query()->sole();
        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $round->public_id), ['verdicts' => [
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['bio'], 'status' => 'accepted'],
            ['requirement' => $this->keys['passport'], 'slot' => $this->keys['number'], 'status' => 'accepted'],
            ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'status' => 'accepted'],
            ['requirement' => $this->keys['licence'], 'slot' => $this->keys['licence_image'], 'status' => 'accepted'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['identity'], 'outcome' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('admin.kyc.section', $round->public_id), ['section' => $this->keys['business'], 'outcome' => 'approve'])->assertSessionHasNoErrors();
        expect($round->refresh()->status)->toBe(KycStatus::Approved);

        // The application is in, and the account waits at the gate.
        $this->account->refresh()->forceFill([
            'personal_details_completed_at' => now(),
            'business_setup_completed_at' => now(),
            'preferred_domain_name' => 'gate-shop',
            'preferred_domain_extension' => '.shop',
            'application_submitted_at' => now(),
        ])->save();
        app(EvaluateActivationReadiness::class)->handle($this->account);
        expect($this->account->refresh()->status)->toBe(AccountStatus::ApprovalPending);

        // The reviewer offers each part with the documents it requires: the
        // optional trade licence is not one, since nothing would ask for it again.
        $this->actingAs($this->staff)->get(route('admin.activations.show', $this->account))
            ->assertInertia(fn (Assert $page) => $page
                ->has('send_back.kyc_sections', 2)
                ->where('send_back.kyc_sections.1.key', $this->keys['business'])
                ->where('send_back.kyc_sections.0.documents', [['key' => $this->keys['passport'], 'name' => 'Passport']])
                ->where('send_back.kyc_sections.1.documents', [['key' => $this->keys['tin'], 'name' => 'TIN']]));

        $this->actingAs($this->staff)
            ->post(route('admin.activations.send-back', $this->account), [
                'kyc_documents' => [$this->keys['licence'] => 'Blurred'],
                'reason' => 'Licence',
            ])
            ->assertSessionHasErrors(['send_back' => __('activation.send_back.errors.kyc_document_not_owed')]);
        expect($round->refresh()->status)->toBe(KycStatus::Approved);

        // The TIN alone goes back.

        $this->actingAs($this->staff)
            ->post(route('admin.activations.send-back', $this->account), [
                'kyc_documents' => [$this->keys['tin'] => 'That TIN belongs to another business'],
                'reason' => 'TIN mismatch',
            ])
            ->assertSessionHasNoErrors();

        expect($round->refresh()->status)->toBe(KycStatus::ResubmissionRequired)
            ->and($this->account->refresh()->status)->toBe(AccountStatus::KycResubmissionRequired);
        Notification::assertSentTo($this->applicant, KycResubmissionRequested::class, fn ($sent) => str_contains($sent->feedback, 'That TIN belongs to another business'));

        // Out of the queue, and not approvable, while it waits on the partner.
        $this->actingAs($this->staff)->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));

        // The partner has exactly one thing to do: the TIN, with the note. Identity
        // stays approved, and the trade licence comes along approved, not asked again.
        $this->actingAs($this->applicant)->get(route('onboarding.status'))
            ->assertInertia(fn (Assert $page) => $page->where('progress.current_step', 'kyc'));
        $this->actingAs($this->applicant)->get(route('kyc.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('batch.groups.0.section.status', 'approved')
                ->where('batch.groups.1.section.status', 'open')
                ->where('feedback', fn ($feedback) => str_contains((string) $feedback, 'That TIN belongs to another business'))
                ->where('batch.groups.1.options.0.sent_back', true)
                ->where('batch.groups.1.options.0.sent_back_note', 'That TIN belongs to another business')
                ->where('batch.groups.1.options.1.sent_back', false)
                ->where('batch.groups.1.options.1.locked', true));

        // They send Business again; Banij approves it; the account is back at the gate.
        $this->actingAs($this->applicant)->post(route('kyc.evidence.value'), ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'value' => '987654321098'])->assertSessionHasNoErrors();
        $this->actingAs($this->applicant)->post(route('kyc.submit'), ['confirm' => 1, 'section' => $this->keys['business']])->assertSessionHasNoErrors();
        $next = KycSubmission::query()->latest('id')->first();
        $this->actingAs($this->staff)->post(route('admin.kyc.evidence-review', $next->public_id), ['verdicts' => [
            ['requirement' => $this->keys['tin'], 'slot' => $this->keys['tin_number'], 'status' => 'accepted'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('admin.kyc.section', $next->public_id), ['section' => $this->keys['business'], 'outcome' => 'approve'])->assertSessionHasNoErrors();

        expect($next->refresh()->status)->toBe(KycStatus::Approved)
            ->and($this->account->refresh()->status)->toBe(AccountStatus::ApprovalPending);
        $this->actingAs($this->staff)->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 1));
    });
});
