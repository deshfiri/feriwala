<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\SupplierAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\StaffEnteredDetail;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The account pages' Personal and Business details (D130): every field shown,
 * filled from the records and from what was sent for verification; each card
 * edited on its own; the round read-only on the KYC tab.
 */

describe('a vendor whose other card has gaps on record', function () {
    it('still saves the Personal card, leaving the gaps as they are, with the reason picked', function () {
        $supplier = Supplier::factory()->create([
            'business_type' => null,
            'country_code' => 'BD',
        ]);

        $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager), 'web')
            ->put(route('admin.suppliers.details.update', $supplier), [
                'contact_person_name' => 'Rahim Uddin',
                'mobile' => (string) $supplier->mobile,
                'alternative_mobile' => '',
                'country_code' => 'BD',
                'reason' => 'Updated to match the verified documents.',
            ])
            ->assertSessionHasNoErrors();

        $supplier->refresh();

        expect($supplier->contact_person_name)->toBe('Rahim Uddin')
            ->and($supplier->business_type)->toBeNull()
            ->and(DB::table('audit_logs')->where('auditable_id', $supplier->id)->where('action', 'like', 'supplier.%')->latest('id')->value('reason'))
            ->toBe('Updated to match the verified documents.');
    });

    it('still asks for the business type on the card that holds it', function () {
        $supplier = Supplier::factory()->create(['business_type' => null, 'country_code' => 'BD']);

        $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager), 'web')
            ->put(route('admin.suppliers.details.update', $supplier), [
                'business_name' => 'Rahim Traders',
                'business_type' => '',
                'reason' => 'Correcting account details.',
            ])
            ->assertSessionHasErrors('business_type');

        expect($supplier->refresh()->business_name)->not->toBe('Rahim Traders');
    });

    it('refuses a save with no reason', function () {
        $supplier = Supplier::factory()->create(['business_type' => 'sole_proprietorship', 'country_code' => 'BD']);

        $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager), 'web')
            ->put(route('admin.suppliers.details.update', $supplier), [
                'contact_person_name' => 'Rahim Uddin',
                'mobile' => (string) $supplier->mobile,
                'country_code' => 'BD',
                'reason' => '',
            ])
            ->assertSessionHasErrors('reason');

        expect($supplier->refresh()->contact_person_name)->not->toBe('Rahim Uddin');
    });
});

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

    it('changes an active business\'s own mobile and email, and back to the sign-in ones (D165)', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $send = fn (array $contacts) => $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsBusiness($account, $contacts));

        $send([
            'use_personal_mobile' => '0', 'business_mobile_country' => 'BD', 'business_mobile' => '01811223344',
            'use_personal_email' => '0', 'business_email' => 'shop@example.com',
        ])->assertSessionHasNoErrors();

        expect($account->refresh()->business_mobile)->toBe('+8801811223344')
            ->and($account->business_email)->toBe('shop@example.com')
            ->and(AuditLog::query()->where('action', 'account.business_contacts_updated_by_staff')->sole()->reason)->toBe('Moved to a new office.');

        $send(['use_personal_mobile' => '0', 'business_mobile' => '12', 'use_personal_email' => '1'])
            ->assertSessionHasErrors('business_mobile');
        $send(['use_personal_mobile' => '1', 'use_personal_email' => '1'])->assertSessionHasNoErrors();

        expect($account->refresh()->business_mobile)->toBeNull()
            ->and($account->business_email)->toBeNull();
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

it("keeps a vendor's home in the Banij format from the Personal card, an older text one shown until then", function () {
    $supplier = Supplier::factory()->create([
        'business_type' => 'sole_proprietorship',
        'country_code' => 'BD',
        'personal_address' => 'Old typed home, Dhaka',
    ]);
    $staff = testPlatformStaff(PlatformRole::SupplierManager);
    $personal = fn (array $more = []) => [
        'contact_person_name' => (string) $supplier->contact_person_name,
        'mobile' => (string) $supplier->mobile,
        'alternative_mobile' => '',
        'country_code' => 'BD',
        'reason' => 'The account holder asked for this change.',
        ...$more,
    ];

    // Saved without touching the address: the older text stays as it is.
    $this->actingAs($staff, 'web')->put(route('admin.suppliers.details.update', $supplier), $personal())->assertSessionHasNoErrors();
    expect($supplier->refresh()->personal_address)->toBe('Old typed home, Dhaka');

    $this->put(route('admin.suppliers.details.update', $supplier), $personal([
        'personal_address_place' => testVendorPlace('House 5, Road 8'),
    ]))->assertSessionHasNoErrors();

    $home = SharedAddress::query()
        ->where('owner_type', AddressOwnerType::Supplier->value)
        ->where('owner_id', $supplier->id)
        ->where('type', SupplierAddressType::Residential->value)
        ->sole();

    expect($home->detailed_address)->toBe('House 5, Road 8')
        ->and($supplier->refresh()->personal_address)->toStartWith('House 5, Road 8')
        ->and($supplier->personal_address)->not->toContain('Old typed home')
        ->and(AuditLog::query()->where('auditable_id', $supplier->id)->latest('id')->first()?->after['personal_address'] ?? null)->toStartWith('House 5, Road 8');

    // The pop-up opens on it next time.
    $this->get(route('admin.suppliers.show', $supplier))
        ->assertInertia(fn (Assert $page) => $page->where('place_forms.personal_address.detailed_address', 'House 5, Road 8'));
});

describe('filling in what is missing (D133)', function () {
    /** @return array<string, mixed> */
    function accountCardsPersonal(BusinessAccount $account, array $changes = []): array
    {
        $owner = $account->owner;

        return [
            'legal_name' => $owner->name,
            'country' => $owner->country ?? 'BD',
            'email' => $owner->email,
            'mobile' => $owner->mobile,
            'reason' => 'The account holder asked for this change.',
            'sections' => ['personal'],
            ...$changes,
        ];
    }

    it('saves a missing National ID number into their KYC, recorded, while the round is open', function () {
        $batch = accountCardsSet($this->superAdmin);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $this->actingAs($account->owner)->get(route('kyc.create'));

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_number' => ACCOUNT_CARDS_NID],
            ]))
            ->assertSessionHasNoErrors();

        [$requirement, $slot] = accountCardsKeys($batch, 'National ID', 'National ID number');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_submitted.facts.id_number.requirement', $requirement)
                ->where('kyc_submitted.facts.id_number.slot', $slot)
                ->where('profile_edit.kyc.open', true));

        expect(AuditLog::query()->where('action', 'kyc.value_recorded_on_behalf')->where('actor_id', $this->superAdmin->id)->exists())->toBeTrue();
    });

    it('saves the number under the identity document chosen: National ID, Passport or Driving Licence', function () {
        $batch = accountCardsSet($this->superAdmin);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $this->actingAs($account->owner)->get(route('kyc.create'));
        [$passport] = accountCardsKeys($batch, 'Passport', 'Passport number');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('profile_edit.kyc.documents.0.name', 'National ID')
                ->where('profile_edit.kyc.documents.1.name', 'Passport')
                ->where('profile_edit.kyc.documents.2.name', 'Driving Licence')
                ->where('profile_edit.kyc.documents.1.number_label', 'Passport number'));

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_document' => $passport, 'id_number' => 'A01234567'],
            ]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_submitted.facts.id_document', 'Passport')
                ->where('kyc_submitted.facts.id_number.label', 'Passport number')
                ->where('kyc_submitted.facts.id_number.requirement', $passport));

        // A document that is not one of the three is refused.
        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_document' => 'no_such_document', 'id_number' => 'X1'],
            ]))
            ->assertSessionHasErrors('kyc.id_document');
    });

    it('refuses a KYC number once the round has been sent for review', function () {
        $batch = accountCardsSet($this->superAdmin);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        $this->actingAs($account->owner)->get(route('kyc.create'));
        accountCardsAnswer($account->owner, $batch, 'National ID', 'National ID number', ACCOUNT_CARDS_NID);
        $account->kycSubmissions()->latest('round')->first()->forceFill(['status' => KycStatus::Submitted, 'submitted_at' => now()])->save();

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_number' => '1111222233334'],
            ]))
            ->assertSessionHasErrors('kyc.id_number');
    });

    /** A partner whose KYC, sent for review, holds a trade licence number. */
    function accountCardsLicensed(User $by, string $number): BusinessAccount
    {
        $batch = accountCardsSet($by);
        $account = testPaidOnboardingAccount(AccountStatus::KycPending);
        test()->actingAs($account->owner)->get(route('kyc.create'));
        accountCardsAnswer($account->owner, $batch, IdentityDocuments::TRADE_LICENCE, 'Trade licence number', $number);
        $account->kycSubmissions()->latest('round')->first()->forceFill(['status' => KycStatus::Submitted, 'submitted_at' => now()])->save();

        return $account;
    }

    function accountCardsCorrectLicence(User $by, BusinessAccount $account, string $number): TestResponse
    {
        return test()->actingAs($by, 'web')->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
            'kyc' => ['trade_licence_number' => $number],
        ]));
    }

    it('lets staff correct the trade licence number their KYC holds, which keeps what they gave (D164)', function () {
        $account = accountCardsLicensed($this->superAdmin, 'TRAD-2026-77');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page->where('profile_edit.kyc.modes.trade_licence_number', 'manual'));

        accountCardsCorrectLicence($this->superAdmin, $account, 'TRAD-2026-8899')->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_facts.trade_licence_number.preview', '••••••••••8899')
                ->where('kyc_facts.trade_licence_number.url', route('admin.accounts.entered-detail', [$account, 'trade_licence_number']))
                ->where('kyc_submitted.facts.trade_licence_number.preview', fn (string $preview) => str_ends_with($preview, '6-77')));

        $audit = AuditLog::query()->where('action', 'account.details_entered_by_staff')->sole();

        expect($audit->before)->toBe(['trade_licence_number' => '••••••••6-77'])
            ->and($audit->after)->toBe(['trade_licence_number' => '••••••••••8899'])
            ->and(DB::table('staff_entered_details')->value('corrects'))->not->toContain('TRAD-2026-77');
    });

    it('shows a different trade licence number given in a later KYC, not the old correction', function () {
        $account = accountCardsLicensed($this->superAdmin, 'TRAD-2026-77');
        accountCardsCorrectLicence($this->superAdmin, $account, 'TRAD-2026-8899')->assertSessionHasNoErrors();

        $field = $account->kycSubmissions()->latest('round')->first()->fields()->sole();
        $field->forceFill(['value' => 'TRAD-2027-0001'])->save();

        $shown = fn (string $ending) => $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_facts.trade_licence_number.preview', fn (string $preview) => str_ends_with($preview, $ending)));
        $shown('0001');

        // The same correction typed again counts for the new number too.
        accountCardsCorrectLicence($this->superAdmin, $account, 'TRAD-2026-8899')->assertSessionHasNoErrors();
        $shown('8899');
    });

    it('puts the trade licence number into their KYC while it is open, over an older correction', function () {
        $account = accountCardsLicensed($this->superAdmin, 'TRAD-2026-77');
        accountCardsCorrectLicence($this->superAdmin, $account, 'TRAD-2026-8899')->assertSessionHasNoErrors();
        $account->kycSubmissions()->latest('round')->first()->forceFill(['status' => KycStatus::Draft, 'submitted_at' => null])->save();

        accountCardsCorrectLicence($this->superAdmin, $account, 'TRAD-2026-77')->assertSessionHasNoErrors();

        expect(StaffEnteredDetail::query()->count())->toBe(0);
        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_facts.trade_licence_number.preview', fn (string $preview) => str_ends_with($preview, '6-77')));
    });

    it('corrects the trade licence number from the activation review too, and leaves it when the box is empty', function () {
        $account = accountCardsLicensed($this->superAdmin, 'TRAD-2026-77');
        $business = fn (string $number) => $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.application.business', $account), [
                'name' => $account->name,
                'use_personal_mobile' => true,
                'use_personal_email' => true,
                'has_address' => false,
                'kyc' => ['trade_licence_number' => $number],
                'reason' => 'The number was mistyped.',
            ])
            ->assertSessionHasNoErrors();

        $business('');
        expect(StaffEnteredDetail::query()->count())->toBe(0);

        $business('TRAD-2026-8899');
        $business('');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page->where('kyc.facts.trade_licence_number.preview', '••••••••••8899'));
    });

    it('keeps numbers their KYC never asked for as typed in by staff, after activation, masked until revealed on record', function () {
        $account = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('profile_edit.kyc.modes.id_number', 'manual')
                ->where('profile_edit.kyc.modes.tin_number', 'manual')
                ->where('profile_edit.kyc.documents.1.key', 'Passport'));

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_document' => 'Passport', 'id_number' => 'A01234567', 'tin_number' => '123456789012'],
            ]))
            ->assertSessionHasNoErrors();

        $detail = StaffEnteredDetail::query()->where('business_account_id', $account->id)->where('field', 'id_number')->sole();
        expect($detail->document)->toBe('Passport')
            ->and(DB::table('staff_entered_details')->where('id', $detail->id)->value('value'))->not->toContain('A01234567');

        $this->actingAs($this->superAdmin, 'web')->get(route('admin.accounts.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc_facts.id_document', 'Passport')
                ->where('kyc_facts.id_number.label', 'Passport number')
                ->where('kyc_facts.id_number.preview', '•••••4567')
                ->where('kyc_facts.tin_number.preview', '••••••••9012')
                ->where('kyc_facts.id_number.url', route('admin.accounts.entered-detail', [$account, 'id_number'])));

        $this->actingAs($this->superAdmin, 'web')
            ->getJson(route('admin.accounts.entered-detail', [$account, 'id_number']))
            ->assertOk()
            ->assertJson(['value' => 'A01234567']);

        expect(AuditLog::query()->where('action', 'account.details_entered_by_staff')->sole()->after)->toMatchArray(['id_number' => '•••••4567', 'id_document' => 'Passport'])
            ->and(AuditLog::query()->where('action', 'account.entered_detail_viewed')->exists())->toBeTrue();

        // Typed again, it replaces the one kept.
        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'kyc' => ['id_document' => 'National ID', 'id_number' => '1990123456789'],
            ]))
            ->assertSessionHasNoErrors();

        expect(StaffEnteredDetail::query()->where('business_account_id', $account->id)->where('field', 'id_number')->sole())
            ->document->toBe('National ID')
            ->value->toBe('1990123456789');
    });

    it("keeps the owner's home in the Banij format, recorded", function () {
        $account = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->superAdmin, 'web')
            ->put(route('admin.accounts.details.profile', $account), accountCardsPersonal($account, [
                'home_place' => testVendorPlace('Flat 4B, Road 11'),
            ]))
            ->assertSessionHasNoErrors();

        expect(app(OnboardingApplication::class)->residentialAddress($account->refresh())?->detailed_address)->toBe('Flat 4B, Road 11')
            ->and(AuditLog::query()->where('action', 'account.home_address_updated_by_staff')->exists())->toBeTrue();
    });
});

it("keeps a vendor's numbers as typed in by staff while they have no open round", function () {
    $supplier = Supplier::factory()->create(['business_type' => 'sole_proprietorship', 'country_code' => 'BD', 'contact_person_name' => 'Before']);

    $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager), 'web')
        ->put(route('admin.suppliers.details.update', $supplier), [
            'contact_person_name' => 'After',
            'mobile' => (string) $supplier->mobile,
            'country_code' => 'BD',
            'kyc' => ['bin_number' => '000111222', 'date_of_birth' => '1990-05-04'],
            'reason' => 'The account holder asked for this change.',
        ])
        ->assertSessionHasNoErrors();

    expect($supplier->refresh()->contact_person_name)->toBe('After')
        ->and(StaffEnteredDetail::query()->where('supplier_id', $supplier->id)->pluck('value', 'field')->all())
        ->toEqual(['bin_number' => '000111222', 'date_of_birth' => '1990-05-04'])
        ->and(AuditLog::query()->where('action', 'supplier.details_entered_by_staff')->exists())->toBeTrue();
});

it('refuses a date of birth that is not a past date, and saves nothing', function () {
    $supplier = Supplier::factory()->create(['business_type' => 'sole_proprietorship', 'country_code' => 'BD', 'contact_person_name' => 'Before']);

    $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager), 'web')
        ->put(route('admin.suppliers.details.update', $supplier), [
            'contact_person_name' => 'After',
            'mobile' => (string) $supplier->mobile,
            'country_code' => 'BD',
            'kyc' => ['date_of_birth' => now()->addDay()->toDateString()],
            'reason' => 'The account holder asked for this change.',
        ])
        ->assertSessionHasErrors('kyc.date_of_birth');

    expect($supplier->refresh()->contact_person_name)->toBe('Before')
        ->and(StaffEnteredDetail::query()->count())->toBe(0);
});
