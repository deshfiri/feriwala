<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Actions\AskForExpiredDocuments;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\KycExpirySettings;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use App\Notifications\Kyc\KycUpdateRequested;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A passport, driving licence or trade licence reaching its expiry date asks
 * the partner to verify that section again; staff choose under Settings → KYC
 * whether that happens, and for which documents (Project Owner, 2026-12-23;
 * D111).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** A partner verified with a passport expiring on the given day, approved on another. */
function kycExpiryApprovedPartner(User $by, string $expires, string $approvedOn): BusinessAccount
{
    $batch = KycBatch::query()->where('key', 'kyc_expiry')->first() ?? tap(KycBatch::create([
        'key' => 'kyc_expiry', 'name' => 'Expiry', 'audience' => KycAudience::Account,
        'is_active' => true, 'is_default' => true, 'selfie_mode' => 'disabled',
    ]), function (KycBatch $batch) use ($by) {
        app(SaveKycBatchStructure::class)->handle($batch, [
            ['name' => 'Identity Verification', 'rule' => 'any', 'required' => true, 'requirements' => IdentityDocuments::options()],
        ], $by);
        app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);
    });

    $version = $batch->refresh()->latestVersion();
    $group = $version->definition['groups'][0];
    $passport = collect($group['requirements'])->firstWhere('name', 'Passport');
    $expiry = collect($passport['slots'])->firstWhere('label', 'Expiry date');

    $account = testBusinessAccount(AccountStatus::Active);
    $round = KycSubmission::query()->create([
        'business_account_id' => $account->id,
        'status' => KycStatus::Approved,
        'round' => 1,
        'purpose' => KycRoundPurpose::Onboarding,
        'kyc_batch_id' => $batch->id,
        'kyc_batch_version_id' => $version->id,
        'selections' => [$group['key'] => [$passport['key']]],
        'submitted_at' => CarbonImmutable::parse($approvedOn)->subDay(),
        'reviewed_at' => CarbonImmutable::parse($approvedOn),
    ]);
    $round->fields()->create([
        'kyc_document_type_id' => KycDocumentType::query()->where('key', $passport['key'])->value('id'),
        'slot_key' => $expiry['key'],
        'value' => $expires,
    ]);

    return $account;
}

describe('Settings → KYC', function () {
    it('asks again for all three by default, and saves what staff choose', function () {
        $this->actingAs($this->staff)->get(route('admin.kyc.settings.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/kyc-settings')
                ->where('settings.asks_again', true)
                ->where('settings.documents', ['Passport', 'Driving Licence', 'Trade Licence']));

        $this->actingAs($this->staff)
            ->put(route('admin.kyc.settings.update'), ['asks_again' => 1, 'documents' => ['Passport']])
            ->assertSessionHasNoErrors();

        expect(app(KycExpirySettings::class)->documents())->toBe(['Passport'])
            ->and(app(KycExpirySettings::class)->covers('Trade Licence'))->toBeFalse();

        // Off, with nothing ticked.
        $this->actingAs($this->staff)
            ->put(route('admin.kyc.settings.update'), ['asks_again' => 0, 'documents' => ''])
            ->assertSessionHasNoErrors();

        expect(app(KycExpirySettings::class)->asksAgain())->toBeFalse();
    });

    it('is closed to staff who may not change KYC settings', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
            ->get(route('admin.kyc.settings.index'))
            ->assertForbidden();
    });
});

describe('the morning check', function () {
    it('asks a partner to verify Identity again once their passport has expired, once', function () {
        $account = kycExpiryApprovedPartner($this->staff, expires: '2027-01-10', approvedOn: '2026-06-01');

        // Not before the day.
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-09')))->toBe(0);

        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-10')))->toBe(1);

        $asked = $account->kycSubmissions()->latest('id')->first();

        expect($asked->status)->toBe(KycStatus::Draft)
            ->and($asked->request_instructions)->toContain('Passport')
            ->and($asked->requested_by)->toBeNull();
        Notification::assertSentTo($account->owner, KycUpdateRequested::class);

        // Asked once: the next morning finds the request already open.
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-01-11')))->toBe(0);
    });

    it('asks nobody when it is switched off, or the document is left out', function () {
        kycExpiryApprovedPartner($this->staff, expires: '2027-01-10', approvedOn: '2026-06-01');

        $this->actingAs($this->staff)->put(route('admin.kyc.settings.update'), ['asks_again' => 1, 'documents' => ['Driving Licence', 'Trade Licence']]);
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-02-01')))->toBe(0);

        $this->actingAs($this->staff)->put(route('admin.kyc.settings.update'), ['asks_again' => 0, 'documents' => ['Passport']]);
        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2027-02-01')))->toBe(0);
    });

    it('does not ask again for a document staff approved knowing it had expired', function () {
        kycExpiryApprovedPartner($this->staff, expires: '2026-05-01', approvedOn: '2026-06-01');

        expect(app(AskForExpiredDocuments::class)->handle(CarbonImmutable::parse('2026-07-01')))->toBe(0);
    });
});
