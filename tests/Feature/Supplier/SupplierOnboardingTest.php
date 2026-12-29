<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\SupplierAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierDraft;
use App\Domain\Supplier\Notifications\SupplierResetPassword;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Data\SmsResult;
use App\Notifications\Account\ContactVerificationCode;
use App\Notifications\Account\ContactVerificationLink;
use App\Notifications\Supplier\SupplierAccountCreated;
use App\Notifications\Supplier\SupplierDeactivated;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Suppliers are opened by Banij staff only: the full profile, an initial
 * password (or a set-password link), drafts, sign-in by email or mobile, a
 * new password owed at first sign-in, contact verification by code or by
 * staff (each recorded as what it was), reset and history, profile edits that
 * reset a changed mobile, deactivation, and the Supplier workspace.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('kyc');

    $this->sms = collect();
    app()->instance(SmsProvider::class, new class($this->sms) implements SmsProvider
    {
        public function __construct(private Collection $sent) {}

        public function send(SmsMessage $message): SmsResult
        {
            $this->sent->push($message);

            return SmsResult::accepted('test');
        }

        public function balance(): ?string
        {
            return null;
        }

        public function name(): string
        {
            return 'spy';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function requiredConfiguration(): array
        {
            return [];
        }

        public function missingConfiguration(): array
        {
            return [];
        }
    });

    $this->manager = testPlatformStaff(PlatformRole::SupplierManager);
});

function onboardingPayload(array $overrides = []): array
{
    return [
        'contact_person_name' => 'Jamal Uddin',
        'email' => 'Acme@Example.com',
        'mobile_country' => 'BD',
        'mobile' => '01812-345678',
        'alternative_mobile_country' => 'BD',
        'alternative_mobile' => '01712345678',
        'identity_document_type' => 'national_id',
        'identity_document_number' => '1990123456789',
        'personal_address' => 'House 4, Road 2, Dhanmondi',
        'business_name' => 'Acme Wholesale',
        'business_type' => 'private_limited',
        'country_code' => 'BD',
        'business_registration_number' => 'C-12345',
        'trade_licence_number' => 'TL-100',
        'business_address' => '12 Motijheel, Dhaka',
        'business_address_place' => testVendorPlace(),
        'warehouse_address' => 'Plot 9, Tejgaon',
        'business_phone_country' => 'BD',
        'business_phone' => '01912345678',
        'business_email' => 'sales@acme.test',
        'website_url' => 'acme.test',
        'tax_identification_number' => '123456789012',
        'business_description' => 'Kitchenware wholesaler.',
        'password_mode' => 'set',
        'password' => testStrongPassword(),
        'password_confirmation' => testStrongPassword(),
        'must_change_password' => '1',
        'reason' => 'Onboarded at the office.',
        ...$overrides,
    ];
}

function onboardedSupplier(array $overrides = []): Supplier
{
    test()->actingAs(test()->manager)->post(route('admin.suppliers.store'), onboardingPayload($overrides))->assertSessionHasNoErrors();

    return Supplier::query()->latest('id')->firstOrFail();
}

describe('creating a Supplier', function () {
    it('opens the account with the full profile, a hashed password and nothing verified', function () {
        Notification::fake();

        $supplier = onboardedSupplier();

        expect($supplier->status)->toBe(SupplierStatus::VerificationPending)
            ->and($supplier->email)->toBe('acme@example.com')
            ->and($supplier->mobile)->toBe('+8801812345678')
            ->and($supplier->alternative_mobile)->toBe('+8801712345678')
            ->and($supplier->business_phone)->toBe('+8801912345678')
            ->and($supplier->website_url)->toBe('https://acme.test')
            ->and($supplier->business_type)->toBe('private_limited')
            ->and($supplier->identity_document_number)->toBe('1990123456789')
            ->and($supplier->must_change_password)->toBeTrue()
            ->and($supplier->created_by)->toBe($this->manager->id)
            ->and($supplier->email_verified_at)->toBeNull()
            ->and($supplier->mobile_verified_at)->toBeNull()
            ->and(Hash::check(testStrongPassword(), $supplier->password))->toBeTrue();

        // The ID number is encrypted at rest; the password never leaves the hash.
        $raw = DB::table('suppliers')->where('id', $supplier->id)->first();
        expect($raw->identity_document_number)->not->toContain('1990123456789');

        $audit = AuditLog::query()->where('action', 'supplier.created_by_staff')->firstOrFail();
        expect(json_encode($audit->after))->not->toContain(testStrongPassword())
            ->and($audit->after['sign_in_setup'])->toBe('set_by_staff');

        Notification::assertSentTo($supplier, SupplierAccountCreated::class);
        Notification::assertNotSentTo($supplier, SupplierResetPassword::class);
    });

    it('can leave the password to the Supplier, through a set-password link', function () {
        Notification::fake();

        $supplier = onboardedSupplier(['password_mode' => 'link', 'password' => '', 'password_confirmation' => '']);

        expect($supplier->must_change_password)->toBeFalse();
        Notification::assertSentTo($supplier, SupplierResetPassword::class);
    });

    it('refuses a duplicate mobile however it is typed, and a number that is not a mobile', function () {
        Notification::fake();
        onboardedSupplier();

        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), onboardingPayload([
            'email' => 'other@example.com',
            'mobile' => '+880 1812 345678',
        ]))->assertSessionHasErrors('mobile');

        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), onboardingPayload([
            'email' => 'other@example.com',
            'mobile' => '0212345678',
        ]))->assertSessionHasErrors('mobile');

        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), onboardingPayload([
            'email' => 'ACME@example.com',
            'mobile' => '01612345678',
        ]))->assertSessionHasErrors('email');

        expect(Supplier::query()->count())->toBe(1);
    });

    it('takes an international mobile number with its own country', function () {
        Notification::fake();

        $supplier = onboardedSupplier(['mobile_country' => 'GB', 'mobile' => '07400 123456', 'alternative_mobile' => '']);

        expect($supplier->mobile)->toBe('+447400123456');
    });

    it('keeps an unfinished registration as a draft, without a password, and finishes it later', function () {
        Notification::fake();

        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), [
            'save_as_draft' => 1,
            'business_name' => 'Half Done Ltd',
            'contact_person_name' => 'Rina',
            'password' => 'secret-should-not-be-kept',
        ])->assertSessionHasNoErrors();

        $draft = SupplierDraft::query()->firstOrFail();
        expect($draft->business_name)->toBe('Half Done Ltd')
            ->and($draft->data)->not->toHaveKey('password')
            ->and(DB::table('supplier_drafts')->value('data'))->not->toContain('Half Done');

        $this->actingAs($this->manager)->get(route('admin.suppliers.create', ['draft' => $draft->public_id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/suppliers/create')
                ->where('draft.data.business_name', 'Half Done Ltd'));

        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), onboardingPayload(['draft' => $draft->public_id]))
            ->assertSessionHasNoErrors();

        expect(SupplierDraft::query()->count())->toBe(0)
            ->and(Supplier::query()->count())->toBe(1);
    });

    it('is staff-only: there is no way for a Supplier to register', function () {
        $this->get('/vendor/register')->assertForbidden();
        $this->post('/vendor/register', onboardingPayload())->assertForbidden();
        $this->postJson('/api/mobile/v1/supplier/auth/register', onboardingPayload())->assertNotFound();

        $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))
            ->post(route('admin.suppliers.store'), onboardingPayload())->assertForbidden();

        expect(Supplier::query()->count())->toBe(0);
    });
});

describe('signing in', function () {
    it('takes the mobile number as well as the email, and asks for a new password first', function () {
        Notification::fake();
        $supplier = onboardedSupplier();

        $this->post(route('supplier.login.store'), ['email' => '01812345678', 'password' => testStrongPassword()])
            ->assertRedirect(route('supplier.dashboard'));
        $this->assertAuthenticatedAs($supplier, 'supplier');

        // Every page leads to the security page until the password is replaced.
        $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.security.edit'));

        // Not the same password again.
        $this->put(route('supplier.security.password.update'), [
            'current_password' => testStrongPassword(),
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
        ])->assertSessionHasErrors('password');

        $this->put(route('supplier.security.password.update'), [
            'current_password' => testStrongPassword(),
            'password' => 'An0ther-Strong-Passw0rd!',
            'password_confirmation' => 'An0ther-Strong-Passw0rd!',
        ])->assertRedirect(route('supplier.dashboard'));

        expect($supplier->fresh()->must_change_password)->toBeFalse()
            ->and($supplier->fresh()->password_changed_at)->not->toBeNull();

        $this->get(route('supplier.dashboard'))->assertOk();
    });

    it('shuts a closed account at once, and signs it in to nothing but the screen that says so (D148)', function () {
        Notification::fake();
        $supplier = onboardedSupplier(['must_change_password' => '0']);
        $admin = testPlatformStaff(PlatformRole::Admin);

        $this->post(route('supplier.login.store'), ['email' => 'acme@example.com', 'password' => testStrongPassword()]);
        $this->assertAuthenticatedAs($supplier, 'supplier');

        // A Supplier Manager may not close an account; an Admin may.
        $this->actingAs($this->manager, 'web')->post(route('admin.suppliers.deactivation.store', $supplier), ['reason' => 'Fraudulent documents.'])
            ->assertForbidden();
        $this->actingAs($admin, 'web')->post(route('admin.suppliers.deactivation.store', $supplier), ['reason' => 'Fraudulent documents.'])
            ->assertSessionHasNoErrors();

        expect($supplier->fresh()->status)->toBe(SupplierStatus::Closed);
        Notification::assertSentTo($supplier, SupplierDeactivated::class);

        // A fresh request reads the account again, as a real browser's would.
        $this->app['auth']->forgetGuards();

        $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.restricted'));

        $this->post(route('supplier.logout'));
        $this->post(route('supplier.login.store'), ['email' => 'acme@example.com', 'password' => testStrongPassword()])
            ->assertSessionHasNoErrors();
        $this->get(route('supplier.restricted'))
            ->assertInertia(fn ($page) => $page->component('supplier/account-restricted')->where('restriction', 'closed'));
    });
});

describe('contact verification', function () {
    it('sends a mobile code the Supplier types on the verification page, recorded as a mobile code', function () {
        Notification::fake();
        $supplier = onboardedSupplier();

        $this->actingAs($this->manager)->post(route('admin.suppliers.contact.code', [$supplier, 'mobile']))
            ->assertSessionHasNoErrors();

        expect($this->sms)->toHaveCount(1);
        $code = preg_replace('/\D/', '', (string) $this->sms->first()->body);
        $code = substr($code, 0, 6);

        // The person is told by email where to type it; the email carries no code.
        Notification::assertSentTo($supplier, ContactVerificationLink::class);

        $link = app(ContactVerifications::class)->link($supplier, 'mobile');
        auth()->guard('web')->logout();

        $this->get($link)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('auth/verify-contact')
            ->where('verified', false)
            ->where('contact', fn ($hint) => ! str_contains($hint, '1812345678')));

        $verifyUrl = URL::temporarySignedRoute('contact-verification.verify', now()->addHour(), [
            'type' => 'supplier', 'identity' => $supplier->public_id, 'channel' => 'mobile',
        ]);

        $this->post($verifyUrl, ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->post($verifyUrl, ['code' => $code])->assertSessionHasNoErrors();

        expect($supplier->fresh()->mobile_verified_at)->not->toBeNull();

        $verified = ContactVerificationEvent::query()->where('event', 'verified')->firstOrFail();
        expect($verified->method)->toBe('mobile_otp')
            ->and(ContactVerificationEvent::query()->where('event', 'failed')->count())->toBe(1)
            ->and(ContactVerificationEvent::query()->where('event', 'code_sent')->value('actor_id'))->toBe($this->manager->id);
    });

    it('sends an email code with a link, verified without signing in, and moves the Supplier on', function () {
        Notification::fake();
        $supplier = onboardedSupplier();
        $supplier->forceFill(['mobile_verified_at' => now()])->save();

        $this->actingAs($this->manager)->post(route('admin.suppliers.contact.code', [$supplier, 'email']))
            ->assertSessionHasNoErrors();

        $code = null;
        Notification::assertSentTo($supplier, ContactVerificationCode::class, function ($notification) use (&$code) {
            $code = $notification->code;

            return true;
        });

        auth()->guard('web')->logout();
        $verifyUrl = URL::temporarySignedRoute('contact-verification.verify', now()->addHour(), [
            'type' => 'supplier', 'identity' => $supplier->public_id, 'channel' => 'email',
        ]);

        $this->post($verifyUrl, ['code' => $code])->assertSessionHasNoErrors();

        // The code works once.
        expect($supplier->fresh()->email_verified_at)->not->toBeNull()
            ->and($supplier->fresh()->status)->toBe(SupplierStatus::KycPending)
            ->and(ContactVerificationEvent::query()->where('event', 'verified')->value('method'))->toBe('email_otp');
    });

    it('says an old link has expired, and refuses a tampered one', function () {
        $supplier = Supplier::factory()->verificationPending()->create();

        $expired = URL::temporarySignedRoute('contact-verification.show', now()->subMinute(), [
            'type' => 'supplier', 'identity' => $supplier->public_id, 'channel' => 'email',
        ]);
        $this->get($expired)->assertInertia(fn (Assert $page) => $page->where('expired', true));

        $this->post(route('contact-verification.verify', ['type' => 'supplier', 'identity' => $supplier->public_id, 'channel' => 'email']), ['code' => '123456'])
            ->assertForbidden();
    });

    it('records a staff verification as staff, with how it was checked and the evidence', function () {
        Notification::fake();
        $supplier = onboardedSupplier();

        $this->actingAs($this->manager)->post(route('admin.suppliers.verify-contact', $supplier), [
            'channel' => 'mobile',
            'reason' => 'The code never arrives on this network.',
            'check_method' => 'video_call',
            'remarks' => 'Saw the SIM card and the NID on camera.',
            'evidence' => UploadedFile::fake()->image('call.png'),
            'confirm' => '1',
        ])->assertSessionHasNoErrors();

        $event = ContactVerificationEvent::query()->where('event', 'manually_verified')->firstOrFail();
        expect($event->method)->toBe('manual')
            ->and($event->check_method)->toBe('video_call')
            ->and($event->actor_id)->toBe($this->manager->id)
            ->and($event->evidence_path)->not->toBeNull()
            ->and(ContactVerificationEvent::query()->where('event', 'verified')->exists())->toBeFalse();

        $this->actingAs($this->manager)->get(route('admin.suppliers.contact.evidence', [$supplier, $event->id]))->assertOk();

        $this->actingAs($this->manager)->get(route('admin.suppliers.show', $supplier))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contact.mobile.by_staff', true)
                ->where('contact.mobile.method', 'manual')
                ->where('contact.email.verified', false)
                ->has('verification_history', 1));
    });

    it('lets only those allowed verify by hand, and keeps mobile and email apart', function () {
        Notification::fake();
        $supplier = onboardedSupplier();

        $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->post(route('admin.suppliers.verify-contact', $supplier), [
            'channel' => 'email', 'reason' => 'Trying.',
        ])->assertForbidden();

        $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->post(route('admin.suppliers.contact.code', [$supplier, 'email']))
            ->assertForbidden();

        $this->actingAs($this->manager)->post(route('admin.suppliers.verify-contact', $supplier), [
            'channel' => 'email', 'reason' => 'Checked on a call.', 'check_method' => 'phone_call',
        ])->assertSessionHasNoErrors();

        expect($supplier->fresh()->email_verified_at)->not->toBeNull()
            ->and($supplier->fresh()->mobile_verified_at)->toBeNull();
    });

    it('resets a verification without touching the account status, and lets it be verified again', function () {
        Notification::fake();
        $supplier = onboardedSupplier();
        $supplier->forceFill(['email_verified_at' => now()])->save();
        $status = $supplier->status;

        $this->actingAs($this->manager)->post(route('admin.suppliers.contact.reset', [$supplier, 'email']), ['reason' => 'Mailbox belongs to a former employee.'])
            ->assertSessionHasNoErrors();

        expect($supplier->fresh()->email_verified_at)->toBeNull()
            ->and($supplier->fresh()->status)->toBe($status)
            ->and(ContactVerificationEvent::query()->where('event', 'reset')->exists())->toBeTrue();

        $this->actingAs($this->manager)->post(route('admin.suppliers.verify-contact', $supplier), [
            'channel' => 'email', 'reason' => 'New mailbox checked.', 'check_method' => 'phone_call',
        ])->assertSessionHasNoErrors();

        expect($supplier->fresh()->email_verified_at)->not->toBeNull();
    });
});

describe('editing a Supplier', function () {
    it('clears the verification of a changed mobile number and records the change', function () {
        Notification::fake();
        $supplier = onboardedSupplier();
        $supplier->forceFill(['mobile_verified_at' => now()])->save();

        $this->actingAs($this->manager)->put(route('admin.suppliers.details.update', $supplier), [
            ...onboardingPayload(),
            'email' => 'changed@example.com',
            'mobile' => '01512345678',
            'identity_document_number' => '',
            'reason' => 'Supplier changed their number.',
        ])->assertSessionHasNoErrors();

        $fresh = $supplier->fresh();
        expect($fresh->mobile)->toBe('+8801512345678')
            ->and($fresh->mobile_verified_at)->toBeNull()
            // The sign-in email and the ID number on file are kept.
            ->and($fresh->email)->toBe('acme@example.com')
            ->and($fresh->identity_document_number)->toBe('1990123456789')
            ->and(ContactVerificationEvent::query()->where('event', 'contact_changed')->exists())->toBeTrue();
    });

    it('lets staff set a new password or require one, never showing it', function () {
        Notification::fake();
        $supplier = onboardedSupplier(['must_change_password' => '0']);

        $this->actingAs($this->manager)->put(route('admin.suppliers.password.update', $supplier), [
            'only_require_change' => '1', 'reason' => 'Shared on a call.',
        ])->assertSessionHasNoErrors();
        expect($supplier->fresh()->must_change_password)->toBeTrue();

        $this->actingAs($this->manager)->put(route('admin.suppliers.password.update', $supplier), [
            'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Brand-New-Passw0rd!',
            'must_change_password' => '0', 'reason' => 'Handed over at the office.',
        ])->assertSessionHasNoErrors();

        expect(Hash::check('Brand-New-Passw0rd!', $supplier->fresh()->password))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'supplier.password_set_by_staff')->get()->toJson())->not->toContain('Brand-New');
    });

    it('asks why, as for a partner, before a password is handed over', function () {
        $supplier = onboardedSupplier(['must_change_password' => '0']);

        $this->actingAs($this->manager)->put(route('admin.suppliers.password.update', $supplier), [
            'only_require_change' => '1', 'reason' => '',
        ])->assertSessionHasErrors('reason');

        expect($supplier->fresh()->must_change_password)->toBeFalse();
    });
});

describe('the Supplier workspace', function () {
    it('counts Suppliers by stage and filters by verification', function () {
        Notification::fake();
        $supplier = onboardedSupplier();
        Supplier::factory()->create();
        $supplier->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($this->manager)->get(route('admin.suppliers.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.total', 2)
                ->where('stats.pending_verification', 1)
                ->where('stats.active', 1));

        $this->actingAs($this->manager)->get(route('admin.suppliers.index', ['email_verified' => 'yes', 'mobile_verified' => 'no', 'search' => '01812345678']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.id', $supplier->public_id));
    });

    it('finds a Vendor by the last six digits of their ID, or by words of their names in any order', function () {
        $rupa = Supplier::factory()->create(['business_name' => 'Rupa Traders', 'contact_person_name' => 'Rupa Begum']);
        Supplier::factory()->create(['business_name' => 'Karim Foods']);
        $serial = substr((string) DB::table('suppliers')->where('id', $rupa->id)->value('reference'), -6);

        foreach ([$serial, 'begum traders'] as $typed) {
            $this->actingAs($this->manager)->get(route('admin.suppliers.index', ['search' => $typed]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('suppliers.data', 1)
                    ->where('suppliers.data.0.id', $rupa->public_id));
        }
    });

    it('counts Under review and Awaiting approval as one "In review" card, and filters by it', function () {
        $underReview = Supplier::factory()->create(['status' => SupplierStatus::UnderReview]);
        $awaiting = Supplier::factory()->create(['status' => SupplierStatus::AwaitingApproval]);
        Supplier::factory()->create(['status' => SupplierStatus::Suspended]);

        $this->actingAs($this->manager)->get(route('admin.suppliers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.in_review', 2));

        $this->actingAs($this->manager)->get(route('admin.suppliers.index', ['status' => 'in_review']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('suppliers.data', 2)
                ->where('suppliers.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$underReview->public_id, $awaiting->public_id])->sort()->values()->all()));
    });
});

describe('addresses in the Banij format (D128)', function () {
    it('keeps a new vendor business address in its address book and writes it out as text', function () {
        Notification::fake();

        $supplier = onboardedSupplier(['business_address_place' => testVendorPlace('House 9, Road 3')]);

        $address = SharedAddress::query()
            ->where('owner_type', AddressOwnerType::Supplier->value)
            ->where('owner_id', $supplier->id)
            ->where('type', SupplierAddressType::Registered->value)
            ->sole();

        expect($address->detailed_address)->toBe('House 9, Road 3')
            ->and($address->postcode)->toBe('1209')
            ->and($supplier->business_address)->toBe(implode("\n", $address->lines()))
            ->and($supplier->business_address)->toContain('Dhanmondi');
    });

    it('refuses a new vendor without a Banij business address', function () {
        $this->actingAs($this->manager)->post(route('admin.suppliers.store'), [
            ...onboardingPayload(),
            'business_address_place' => ['area_id' => '', 'detailed_address' => ''],
        ])->assertSessionHasErrors(['business_address_place.area_id', 'business_address_place.detailed_address']);

        expect(Supplier::query()->count())->toBe(0);
    });

    it('keeps an older text address until a Banij one replaces it, and adds a warehouse', function () {
        Notification::fake();
        $supplier = onboardedSupplier();
        $supplier->forceFill(['business_address' => 'Old typed address'])->save();
        SharedAddress::query()->where('owner_id', $supplier->id)->delete();

        $payload = [...onboardingPayload(), 'identity_document_number' => '', 'reason' => 'Fixing the addresses.'];
        unset($payload['business_address_place']);

        $this->actingAs($this->manager)->put(route('admin.suppliers.details.update', $supplier), [
            ...$payload,
            'business_address' => 'Old typed address',
            'warehouse_address_place' => testVendorPlace('Plot 7, Tejgaon'),
        ])->assertSessionHasNoErrors();

        $fresh = $supplier->fresh();
        expect($fresh->business_address)->toBe('Old typed address')
            ->and($fresh->warehouse_address)->toStartWith('Plot 7, Tejgaon')
            ->and(SharedAddress::query()->where('owner_id', $supplier->id)->where('type', SupplierAddressType::Pickup->value)->count())->toBe(1);

        $this->actingAs($this->manager)->put(route('admin.suppliers.details.update', $supplier), [
            ...$payload,
            'business_address' => 'Old typed address',
            'business_address_place' => testVendorPlace('House 1, Road 1'),
        ])->assertSessionHasNoErrors();

        expect($supplier->fresh()->business_address)->toStartWith('House 1, Road 1')
            ->and(AuditLog::query()->where('action', 'supplier.profile_updated_by_staff')->count())->toBe(2);
    });

    it('lets the vendor give their own business address in the Banij format', function () {
        $supplier = supplierTestSignIn(Supplier::factory()->create(['business_address' => 'Old typed address']));

        $this->patch(route('supplier.profile.update'), [
            'contact_person_name' => $supplier->contact_person_name,
            'locale' => 'en',
            'business_address_place' => testVendorPlace('Shop 4, New Market'),
        ])->assertSessionHasNoErrors();

        expect($supplier->refresh()->business_address)->toStartWith('Shop 4, New Market')
            ->and(SharedAddress::query()->where('owner_id', $supplier->id)->where('type', SupplierAddressType::Registered->value)->count())->toBe(1);
    });
});
