<?php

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
