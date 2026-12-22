<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Supplier\Models\Supplier;
use App\Support\References\BusinessId;
use App\Support\References\VendorNumber;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A vendor's ID is its business ID, `BNJ-V-MMYY-000001` (D102); before that it
 * was `BJV` and eight digits, and before that a dated `SUP-` code. Their KYC review has a page of its own,
 * reached from the vendor's KYC tab and from Manage KYC.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

it('gives a new vendor a business ID of its own', function () {
    $vendors = Supplier::factory()->count(5)->create();

    foreach ($vendors as $vendor) {
        expect(BusinessId::matches(BusinessId::VENDOR, $vendor->reference))->toBeTrue()
            ->and($vendor->reference)->toStartWith('BNJ-V-')
            ->and(strlen($vendor->reference))->toBe(17);
    }

    expect($vendors->pluck('reference')->unique())->toHaveCount(5);
});

it('moves every existing vendor from the old SUP code onto a BJV number, and keeps the column locked afterwards', function () {
    // As it was then: before business IDs (D102), new vendors were given BJV numbers.
    DB::table('business_id_sequences')->delete();
    $old = Supplier::factory()->create();
    $kept = Supplier::factory()->create();

    DB::statement('ALTER TABLE suppliers DISABLE TRIGGER suppliers_locked_columns');
    DB::table('suppliers')->where('id', $old->id)->update(['reference' => 'SUP-260921-ABCDEFGH']);
    DB::statement('ALTER TABLE suppliers ENABLE TRIGGER suppliers_locked_columns');
    $keptNumber = $kept->reference;

    (require database_path('migrations/2027_01_13_110000_give_vendors_bjv_numbers.php'))->up();

    expect(VendorNumber::matches($old->refresh()->reference))->toBeTrue()
        ->and($kept->refresh()->reference)->toBe($keptNumber);

    // The reference is still locked against change once the migration is done.
    expect(fn () => DB::table('suppliers')->where('id', $kept->id)->update(['reference' => 'BJV12345678']))
        ->toThrow(Exception::class);
});

it('keeps the review off the vendor page, on a page of its own linked from the KYC card', function () {
    $supplier = Supplier::factory()->kycPending()->create();
    $supplier->kycSubmissions()->create(['round' => 1, 'status' => 'submitted', 'submitted_at' => now()]);

    $this->actingAs($this->admin)
        ->get(route('admin.suppliers.show', $supplier->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('batch')
            ->missing('round')
            ->where('kyc.review_url', route('admin.suppliers.kyc.review', $supplier->public_id))
            ->where('kyc.manage_url', route('admin.suppliers.kyc.manage', $supplier->public_id)));

    $this->actingAs($this->admin)
        ->get(route('admin.suppliers.kyc.review', $supplier->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/suppliers/kyc-review')
            ->where('supplier.reference', $supplier->reference)
            ->has('round'));

    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
        ->get(route('admin.suppliers.kyc.review', $supplier->public_id))
        ->assertForbidden();
});

it('has no review link while the vendor has sent nothing', function () {
    $supplier = Supplier::factory()->kycPending()->create();

    $this->actingAs($this->admin)
        ->get(route('admin.suppliers.show', $supplier->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('kyc.review_url', null));
});
