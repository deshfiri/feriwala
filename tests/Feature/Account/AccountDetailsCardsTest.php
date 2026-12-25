<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The account pages' Personal and Business details (D130): every field shown,
 * filled from the records and from what was sent for verification; each card
 * edited on its own; the round read-only on the KYC tab.
 */

const ACCOUNT_CARDS_NID = '1990123456789';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');
    Notification::fake();
    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** The live partner set: the identity documents, and a trade licence and a TIN. */
function accountCardsSet(User $by): KycBatch
{
    $batch = KycBatch::create([
        'key' => 'account_cards',
        'name' => 'Account cards',
        'audience' => KycAudience::Account,
        'is_active' => true,
        'is_default' => true,
        'selfie_mode' => 'disabled',
    ]);

    app(SaveKycBatchStructure::class)->handle($batch, [
        ['name' => 'Identity Verification', 'rule' => 'any', 'required' => true, 'requirements' => IdentityDocuments::options()],
        ['name' => 'Business Verification', 'rule' => 'all', 'required' => true, 'requirements' => [
            ['name' => IdentityDocuments::TRADE_LICENCE, 'required' => true, 'slots' => IdentityDocuments::slots(IdentityDocuments::TRADE_LICENCE)],
            ['name' => IdentityDocuments::TIN, 'required' => true, 'slots' => IdentityDocuments::slots(IdentityDocuments::TIN)],
        ]],
    ], $by);
    app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);

    return $batch->refresh();
}

/** @return array{0: string, 1: string} the requirement and slot keys of one item */
function accountCardsKeys(KycBatch $batch, string $document, string $label): array
{
    foreach ($batch->latestVersion()->definition['groups'] as $group) {
        foreach ($group['requirements'] as $requirement) {
            foreach ($requirement['slots'] as $slot) {
                if ($requirement['name'] === $document && $slot['label'] === $label) {
                    return [$requirement['key'], $slot['key']];
                }
            }
        }
    }

    throw new RuntimeException("No {$document} › {$label}");
}

function accountCardsAnswer(User $applicant, KycBatch $batch, string $document, string $label, string $value): void
{
    [$requirement, $slot] = accountCardsKeys($batch, $document, $label);

    test()->actingAs($applicant)
        ->post(route('kyc.evidence.value'), ['requirement' => $requirement, 'slot' => $slot, 'value' => $value])
        ->assertSessionHasNoErrors();
}

describe('what was sent for verification', function () {
    it('fills the cards from the round, every number masked, and shows the round only to read', function () {
        $batch = accountCardsSet($this->superAdmin);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $applicant = $account->owner;
        $this->actingAs($applicant)->get(route('kyc.create'));

        accountCardsAnswer($applicant, $batch, 'National ID', 'National ID number', ACCOUNT_CARDS_NID);
        accountCardsAnswer($applicant, $batch, 'National ID', 'Date of birth', '25/03/1990');
        accountCardsAnswer($applicant, $batch, IdentityDocuments::TRADE_LICENCE, 'Trade licence number', 'TRAD-2026-77');
        accountCardsAnswer($applicant, $batch, IdentityDocuments::TIN, 'TIN number', '445566778899');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(function (Assert $page) {
                $page->where('kyc_submitted.facts.id_document', 'National ID')
                    ->where('kyc_submitted.facts.id_number.label', 'National ID number')
                    ->where('kyc_submitted.facts.date_of_birth', '25 Mar 1990')
                    ->where('kyc_submitted.facts.trade_licence_number.label', 'Trade licence number')
                    ->where('kyc_submitted.facts.tin_number.label', 'TIN number')
                    ->where('kyc_submitted.facts.bin_number', null)
                    // Read here, decided on the review page.
                    ->where('kyc_submitted.batch.review.can_judge', false);

                $json = json_encode($page->toArray()['props']['kyc_submitted']);

                // Never the whole number in the page; only its last digits.
                expect($json)->not->toContain(ACCOUNT_CARDS_NID)
                    ->and($json)->not->toContain('445566778899')
                    ->and($json)->toContain('6789');
            });
    });

    it('says nothing was sent while the partner has given nothing', function () {
        $account = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page->where('kyc_submitted', null));
    });
});

it('lists only websites Banij has set up, each opening its page in the panel', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $live = Website::factory()->forAccount($account)->active()->create(['domain' => 'shop.example.com']);
    Website::factory()->forAccount($account)->create(['domain' => null]);

    $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
        ->assertInertia(fn (Assert $page) => $page
            ->has('websites', 1)
            ->where('websites.0.address', 'shop.example.com')
            ->where('websites.0.url', route('admin.websites.show', $live->public_id)));
});

describe("an active partner's business address", function () {
    /** @return array<string, mixed> */
    function accountCardsBusiness(BusinessAccount $account, array $changes = []): array
    {
        return [
            'business_name' => $account->name,
            'reason' => 'Moved to a new office.',
            'sections' => ['business'],
            ...$changes,
        ];
    }

    it('keeps it in the Banij format, recorded with the reason', function () {
        $account = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, [
                'has_address' => '1',
                ...testVendorPlace('House 9, Road 2'),
            ]))
            ->assertSessionHasNoErrors();

        $address = app(OnboardingApplication::class)->businessAddress($account->refresh());

        expect($address?->detailed_address)->toBe('House 9, Road 2')
            ->and($address?->area_id)->not->toBeNull();

        $audit = AuditLog::query()->where('action', 'account.business_address_updated_by_staff')->sole();

        expect($audit->reason)->toBe('Moved to a new office.')
            ->and($audit->after['business_address'][0])->toBe('House 9, Road 2');
    });

    it('leaves it alone when it is sent back as it stands, or not at all', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $place = ['has_address' => '1', ...testVendorPlace('House 9, Road 2')];

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, $place))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, $place))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, ['has_address' => '0', 'business_name' => 'Renamed Traders']))
            ->assertSessionHasNoErrors();

        expect(AuditLog::query()->where('action', 'account.business_address_updated_by_staff')->count())->toBe(1)
            ->and(app(OnboardingApplication::class)->businessAddress($account->refresh())?->detailed_address)->toBe('House 9, Road 2')
            ->and($account->name)->toBe('Renamed Traders');
    });

    it('asks for the whole address once any of it is given', function () {
        $account = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, [
                'has_address' => '1',
                'detailed_address' => 'House 9, Road 2',
            ]))
            ->assertSessionHasErrors('area_id');
    });
});

it("saves one vendor card's fields and keeps every field the other card holds", function () {
    $supplier = Supplier::factory()->create([
        'business_type' => 'sole_proprietorship',
        'country_code' => 'BD',
        'website_url' => 'https://vendor.example.com',
        'business_description' => 'Wholesale rice.',
        'trade_licence_number' => 'TRAD-1',
    ]);
    $staff = testPlatformStaff(PlatformRole::SupplierManager);

    $this->actingAs($staff, 'web')
        ->put(route('admin.suppliers.details.update', $supplier), [
            // The Personal pop-up's fields only.
            'contact_person_name' => 'Rahim Uddin',
            'mobile' => (string) $supplier->mobile,
            'alternative_mobile' => '',
            'country_code' => (string) $supplier->country_code,
            'reason' => 'The account holder asked for this change.',
        ])
        ->assertSessionHasNoErrors();

    $supplier->refresh();

    expect($supplier->contact_person_name)->toBe('Rahim Uddin')
        ->and($supplier->website_url)->toBe('https://vendor.example.com')
        ->and($supplier->business_description)->toBe('Wholesale rice.')
        ->and($supplier->trade_licence_number)->toBe('TRAD-1');
});
