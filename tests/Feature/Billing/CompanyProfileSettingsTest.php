<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Settings\CompanyProfile;
use App\Domain\Settings\PrintBrand;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Settings → Company details: the legal company every Banij invoice
 * and receipt is issued under.
 */

function companyProfilePayload(array $overrides = []): array
{
    return [
        'legal_name' => 'Winter Technologies Limited',
        'trading_name' => 'Banij',
        'address' => "House 12, Road 5\nDhanmondi, Dhaka 1205",
        'phone' => '+8809600000000',
        'email' => 'accounts@banij.test',
        'website' => 'https://banij.test',
        'bin' => '004567891-0101',
        'tin' => '123456789012',
        'trade_licence' => 'TRAD/DNCC/012345/2026',
        'document_note' => 'Payment is due on receipt.',
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

it('shows the company details screen to someone who manages settings', function () {
    $this->actingAs($this->admin)
        ->get(route('admin.company-profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/company-profile')
            ->where('company.legal_name', null)
            ->where('fallback.name', config('app.name')));
});

it('saves every field and records who changed it', function () {
    $this->actingAs($this->admin)
        ->put(route('admin.company-profile.update'), companyProfilePayload())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $details = app(CompanyProfile::class)->details();

    expect($details['legal_name'])->toBe('Winter Technologies Limited')
        ->and($details['trading_name'])->toBe('Banij')
        ->and($details['bin'])->toBe('004567891-0101')
        ->and($details['document_note'])->toBe('Payment is due on receipt.');

    $log = AuditLog::query()->where('action', 'settings.company_profile_updated')->sole();

    expect($log->actor_id)->toBe($this->admin->id)
        ->and($log->after['legal_name'])->toBe('Winter Technologies Limited');
});

it('clears a field left blank, and falls back to the old sources for the contact lines', function () {
    config(['company.phone' => '09611111111']);

    $this->actingAs($this->admin)->put(route('admin.company-profile.update'), companyProfilePayload());
    $this->actingAs($this->admin)->put(route('admin.company-profile.update'), companyProfilePayload(['bin' => '', 'phone' => '']));

    $details = app(CompanyProfile::class)->details();

    expect($details['bin'])->toBeNull()
        ->and($details['phone'])->toBe('09611111111');
});

it('requires both names and a real email and website', function () {
    $this->actingAs($this->admin)
        ->put(route('admin.company-profile.update'), companyProfilePayload([
            'legal_name' => '',
            'trading_name' => '',
            'email' => 'not-an-email',
            'website' => 'javascript:alert(1)',
        ]))
        ->assertSessionHasErrors(['legal_name', 'trading_name', 'email', 'website']);

    expect(app(CompanyProfile::class)->stored()['legal_name'])->toBeNull();
});

it('refuses staff who may not manage settings', function () {
    $orders = testPlatformStaff(PlatformRole::OrderManager);

    $this->actingAs($orders)->get(route('admin.company-profile.edit'))->assertForbidden();
    $this->actingAs($orders)->put(route('admin.company-profile.update'), companyProfilePayload())->assertForbidden();

    expect(app(CompanyProfile::class)->stored()['legal_name'])->toBeNull();
});

it('heads Banij\'s own order invoices with the registered name, trading as the brand', function () {
    $this->actingAs($this->admin)->put(route('admin.company-profile.update'), companyProfilePayload());

    $brand = app(PrintBrand::class)->banij();

    expect($brand['name'])->toBe('Winter Technologies Limited')
        ->and($brand['trading_as'])->toBe('Banij')
        ->and($brand['phone'])->toBe('+8809600000000');
});
