<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\BusinessIds\ReplaceBusinessIds;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Models\Supplier;
use App\Support\References\BusinessId;
use App\Support\References\PartnerNumber;
use App\Support\References\VendorNumber;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * D102: every partner and vendor is known by one business ID,
 * BNJ-P-MMYY-000001 / BNJ-V-MMYY-000001, numbered by registration.
 */

/** As before the replacement: no counters, so accounts get the IDs they used to. */
function businessIdsBefore(): void
{
    DB::table('business_id_sequences')->delete();
}

function businessIdPartner(string $registered, bool $closed = false): BusinessAccount
{
    $account = BusinessAccount::factory()->create();
    DB::table('business_accounts')->where('id', $account->id)->update(['created_at' => $registered]);
    $closed && $account->delete();

    return $account;
}

function businessIdVendor(string $registered): Supplier
{
    $vendor = Supplier::factory()->create();
    DB::table('suppliers')->where('id', $vendor->id)->update(['created_at' => $registered]);

    return $vendor;
}

function businessIdOf(BusinessAccount|Supplier $account): ?string
{
    return $account instanceof Supplier
        ? DB::table('suppliers')->where('id', $account->id)->value('reference')
        : DB::table('business_accounts')->where('id', $account->id)->value('partner_number');
}

it('writes the ID as BNJ, P or V, the month and year, and a serial of six digits', function () {
    $december = CarbonImmutable::parse('2026-12-31 23:30', 'Asia/Dhaka');

    expect(BusinessId::make(BusinessId::PARTNER, $december, 1))->toBe('BNJ-P-1226-000001')
        ->and(BusinessId::make(BusinessId::VENDOR, $december, 1250))->toBe('BNJ-V-1226-001250')
        ->and(BusinessId::make(BusinessId::PARTNER, $december, 1234567))->toBe('BNJ-P-1226-1234567')
        // The month is Bangladesh's: 30 minutes past midnight in Dhaka is still the 31st in UTC.
        ->and(BusinessId::make(BusinessId::PARTNER, CarbonImmutable::parse('2026-12-31 18:30', 'UTC'), 2))->toBe('BNJ-P-0127-000002')
        ->and(BusinessId::matches(BusinessId::PARTNER, 'BNJ-P-1226-000001'))->toBeTrue()
        ->and(BusinessId::matches(BusinessId::VENDOR, 'BNJ-P-1226-000001'))->toBeFalse()
        ->and(BusinessId::matches(BusinessId::PARTNER, 'BNJ-P-1326-000001'))->toBeFalse()
        ->and(BusinessId::serial(BusinessId::VENDOR, 'BNJ-V-0127-000351'))->toBe(351);
});

it('numbers new partners and vendors one after another, each on their own, never starting again', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Dhaka'));
    $first = BusinessAccount::factory()->create();
    $second = BusinessAccount::factory()->create();
    $vendor = Supplier::factory()->create();

    $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00', 'Asia/Dhaka'));
    $january = BusinessAccount::factory()->create();

    expect(businessIdOf($first))->toBe('BNJ-P-1226-000001')
        ->and(businessIdOf($second))->toBe('BNJ-P-1226-000002')
        ->and(businessIdOf($vendor))->toBe('BNJ-V-1226-000001')
        ->and(businessIdOf($january))->toBe('BNJ-P-0127-000003');
});

describe('replacing the IDs accounts had', function () {
    beforeEach(function () {
        businessIdsBefore();
        $this->later = businessIdPartner('2026-03-10 09:00:00');
        $this->oldest = businessIdPartner('2025-11-02 18:00:00');
        $this->closed = businessIdPartner('2026-01-15 12:00:00', closed: true);
        $this->unnumbered = businessIdPartner('2026-06-01 08:00:00');
        DB::table('business_accounts')->where('id', $this->unnumbered->id)->update(['partner_number' => null]);
        $this->newerVendor = businessIdVendor('2026-02-20 11:00:00');
        $this->olderVendor = businessIdVendor('2025-12-24 11:00:00');
        $this->oldIds = [businessIdOf($this->later), businessIdOf($this->olderVendor)];
    });

    it('had the old IDs to begin with', function () {
        expect(PartnerNumber::matches((string) $this->oldIds[0]))->toBeTrue()
            ->and(VendorNumber::matches((string) $this->oldIds[1]))->toBeTrue();
    });

    it('says what it would do on a dry run, and changes nothing', function () {
        $this->artisan('business-ids')
            ->expectsOutputToContain('Dry run: nothing was changed.')
            ->assertSuccessful();

        expect(businessIdOf($this->later))->toBe($this->oldIds[0])
            ->and(DB::table('business_id_history')->count())->toBe(0)
            ->and(DB::table('business_id_sequences')->count())->toBe(0);

        $plan = app(ReplaceBusinessIds::class)->plan();
        expect($plan['problems'])->toBe([])
            ->and($plan['kinds']['partner'])->toMatchArray(['total' => 4, 'to_replace' => 4, 'old' => 3, 'empty' => 1, 'next_serial' => 5])
            ->and($plan['kinds']['vendor'])->toMatchArray(['total' => 2, 'to_replace' => 2, 'old' => 2, 'next_serial' => 3]);
    });

    it('numbers them by registration, oldest first, closed ones too, keeping each old ID privately', function () {
        $updatedAt = DB::table('business_accounts')->where('id', $this->later->id)->value('updated_at');
        $before = app(ReplaceBusinessIds::class)->fingerprint();

        $this->artisan('business-ids', ['--apply' => true])
            ->expectsOutputToContain('Every account is on a business ID, none twice.')
            ->assertSuccessful();

        expect(businessIdOf($this->oldest))->toBe('BNJ-P-1125-000001')
            ->and(businessIdOf($this->closed))->toBe('BNJ-P-0126-000002')
            ->and(businessIdOf($this->later))->toBe('BNJ-P-0326-000003')
            ->and(businessIdOf($this->unnumbered))->toBe('BNJ-P-0626-000004')
            ->and(businessIdOf($this->olderVendor))->toBe('BNJ-V-1225-000001')
            ->and(businessIdOf($this->newerVendor))->toBe('BNJ-V-0226-000002')
            ->and(DB::table('business_id_history')->where('old_id', $this->oldIds[0])->value('new_id'))->toBe('BNJ-P-0326-000003')
            ->and(DB::table('business_id_history')->where('kind', 'vendor')->count())->toBe(2)
            ->and(DB::table('business_accounts')->where('id', $this->later->id)->value('updated_at'))->toBe($updatedAt)
            ->and(app(ReplaceBusinessIds::class)->fingerprint())->toBe($before)
            ->and(AuditLog::query()->where('action', 'account.business_ids_replaced')->count())->toBe(1);

        // The vendor's ID is locked again, and the private list can only be added to.
        expect(fn () => DB::transaction(fn () => DB::table('suppliers')->where('id', $this->olderVendor->id)->update(['reference' => 'BNJ-V-1225-999999'])))->toThrow(Exception::class)
            ->and(fn () => DB::transaction(fn () => DB::table('business_id_history')->delete()))->toThrow(Exception::class);

        // New ones carry on from the last serial, in the month they register.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00', 'Asia/Dhaka'));
        expect(businessIdOf(BusinessAccount::factory()->create()))->toBe('BNJ-P-1226-000005')
            ->and(businessIdOf(Supplier::factory()->create()))->toBe('BNJ-V-1226-000003');
    });

    it('changes nothing when run again, and gives only an account still without one the next serial', function () {
        $this->artisan('business-ids', ['--apply' => true])->assertSuccessful();
        $given = DB::table('business_accounts')->orderBy('id')->pluck('partner_number', 'id')->all();

        $this->artisan('business-ids', ['--apply' => true])->assertSuccessful();
        expect(DB::table('business_accounts')->orderBy('id')->pluck('partner_number', 'id')->all())->toBe($given)
            ->and(DB::table('business_id_history')->count())->toBe(6);

        // One that registered during the replacement, with an old ID.
        $straggler = BusinessAccount::factory()->create();
        DB::table('business_accounts')->where('id', $straggler->id)->update(['partner_number' => 'BJ12345678901', 'created_at' => '2026-12-22 11:00:00']);
        $this->artisan('business-ids', ['--check' => true])->assertFailed();

        $this->artisan('business-ids', ['--apply' => true])->assertSuccessful();
        expect(businessIdOf($straggler))->toBe('BNJ-P-1226-000006');
        $this->artisan('business-ids', ['--check' => true])->assertSuccessful();
    });

    it('keeps nothing when it cannot finish', function () {
        DB::table('business_accounts')->where('id', $this->later->id)->update(['created_at' => null]);

        $this->artisan('business-ids', ['--apply' => true])
            ->expectsOutputToContain('has no registration date')
            ->assertFailed();

        expect(businessIdOf($this->oldest))->not->toStartWith('BNJ')
            ->and(DB::table('business_id_history')->count())->toBe(0)
            ->and(DB::table('business_id_sequences')->count())->toBe(0);
    });

    it('still finds an account by the ID it had, and shows only the new one', function () {
        $this->artisan('business-ids', ['--apply' => true])->assertSuccessful();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))
            ->get(route('admin.accounts.index', ['search' => $this->oldIds[0]]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts.data', 1)
                ->where('accounts.data.0.partner_number', 'BNJ-P-0326-000003'));

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.suppliers.index', ['search' => $this->oldIds[1]]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.reference', 'BNJ-V-1225-000001'));
    });
});
