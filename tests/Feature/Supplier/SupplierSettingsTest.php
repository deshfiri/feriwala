<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The vendor panel's Settings, laid out like the partner and admin panels'
 * (owner, 2026-12-27): where the vendor stands beside the details card's
 * title, and since when, come with the profile.
 */

test('a vendor\'s profile says where the vendor stands and since when', function () {
    $supplier = supplierTestSignIn(Supplier::factory()->create());

    $this->get(route('supplier.profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/profile')
            ->where('profile.status.label', $supplier->status->label())
            ->where('profile.status.tone', $supplier->status->tone())
            ->where('profile.member_since', $supplier->created_at->toIso8601String()));
});

test('a rejected vendor sees it in the pill\'s tone, not only its words', function () {
    // One suspended has no profile page to see it on (D147).
    supplierTestSignIn(Supplier::factory()->create(['status' => SupplierStatus::Rejected]));

    $this->get(route('supplier.profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('profile.status.tone', 'danger'));
});

/* What a vendor keeps up to date itself (D165). */

test('a vendor changes what its business is reached on, on record', function () {
    $supplier = supplierTestSignIn(Supplier::factory()->create());

    $this->get(route('supplier.profile.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('profile.business_phone', $supplier->mobile)
            ->where('profile.business_email', $supplier->email));

    $this->patch(route('supplier.profile.update'), [
        'business_phone_country' => 'BD',
        'business_phone' => '01811223344',
        'business_email' => 'Sales@Example.com',
        'website_url' => 'example.com',
        'business_description' => 'Cotton shirts',
        'business_address_place' => testVendorPlace('Shop 4, New Market'),
        'warehouse_address_place' => testVendorPlace('Plot 7, Tejgaon'),
    ])->assertSessionHasNoErrors();

    $supplier->refresh();
    expect($supplier->business_phone)->toBe('+8801811223344')
        ->and($supplier->business_email)->toBe('sales@example.com')
        ->and($supplier->website_url)->toBe('https://example.com')
        ->and($supplier->business_address)->toStartWith('Shop 4, New Market')
        ->and($supplier->warehouse_address)->toStartWith('Plot 7, Tejgaon');

    $audit = AuditLog::query()->where('action', 'supplier.profile_updated')->sole();
    expect($audit->actor_type)->toBe('supplier')
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->after['business_phone'])->toBe('+8801811223344');
});

test('a business phone and email that are the sign-in ones are kept as none of its own', function () {
    $supplier = supplierTestSignIn(Supplier::factory()->create(['business_phone' => '+8801811223344', 'business_email' => 'sales@example.com']));

    $this->patch(route('supplier.profile.update'), [
        'business_phone' => $supplier->mobile,
        'business_email' => strtoupper($supplier->email),
    ])->assertSessionHasNoErrors();

    expect($supplier->refresh()->business_phone)->toBeNull()
        ->and($supplier->business_email)->toBeNull();
});

test('a vendor changes its contact person, other mobile and home address', function () {
    $supplier = supplierTestSignIn(Supplier::factory()->create());

    $this->patch(route('supplier.profile.update'), [
        'contact_person_name' => 'Karim Uddin',
        'alternative_mobile' => '01911223344',
        'locale' => 'en',
        'personal_address_place' => testVendorPlace('Flat 3, Lake Road'),
    ])->assertSessionHasNoErrors();

    expect($supplier->refresh()->contact_person_name)->toBe('Karim Uddin')
        ->and($supplier->alternative_mobile)->toBe('+8801911223344')
        ->and($supplier->personal_address)->toStartWith('Flat 3, Lake Road');

    $this->patch(route('supplier.profile.update'), ['contact_person_name' => '', 'alternative_mobile' => '12'])
        ->assertSessionHasErrors(['contact_person_name', 'alternative_mobile']);
});

test('what a vendor signs in with, its name and its licence stay with staff', function () {
    $supplier = supplierTestSignIn(Supplier::factory()->create());
    $was = $supplier->only(['email', 'mobile', 'business_name', 'trade_licence_number', 'status']);

    $this->patch(route('supplier.profile.update'), [
        'email' => 'new@example.com',
        'mobile' => '+8801811223344',
        'business_name' => 'Another name',
        'trade_licence_number' => 'TL-9',
        'status' => 'active',
        'business_description' => 'Cotton shirts',
    ])->assertSessionHasNoErrors();

    expect($supplier->refresh()->only(array_keys($was)))->toEqual($was)
        ->and($supplier->business_description)->toBe('Cotton shirts');
});
