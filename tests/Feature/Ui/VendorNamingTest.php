<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Suppliers are called Vendors wherever a person reads it (D63): in either
 * language, in stored wording, and in the address bar, with every old address
 * still landing where it used to.
 */

/**
 * Every line of every language file, flattened.
 *
 * @return array<string, string>
 */
function vendorNamingLines(string $locale): array
{
    $lines = [];

    foreach (glob(lang_path($locale.'/*.php')) ?: [] as $file) {
        $group = basename($file, '.php');

        foreach (Arr::dot(require $file) as $key => $line) {
            if (is_string($line)) {
                $lines["{$group}.{$key}"] = $line;
            }
        }
    }

    return $lines;
}

it('never calls anyone a Supplier in English', function () {
    $offending = array_filter(
        vendorNamingLines('en'),
        // A ":supplier" placeholder is a parameter name, not a word anyone reads.
        fn (string $line): bool => (bool) preg_match('/(?<![:\w])suppliers?\b/i', $line),
    );

    expect($offending)->toBe([]);
});

it('never calls anyone a Supplier in Bangla', function () {
    $offending = array_filter(
        vendorNamingLines('bn'),
        fn (string $line): bool => (bool) preg_match('/\x{09B8}\x{09BE}\x{09AA}\x{09CD}\x{09B2}\x{09BE}|সরবরাহকারী|(?<![:\w])suppliers?\b/iu', $line),
    );

    expect($offending)->toBe([]);
});

it('names the sidebar and statuses Vendor', function () {
    expect(__('nav.suppliers', [], 'en'))->toBe('Vendors')
        ->and(__('nav.suppliers', [], 'bn'))->toBe('ভেন্ডর')
        ->and(__('status.order_fulfillment.supplier_confirmation_pending', [], 'en'))->not->toContain('Supplier');
});

it('renames wording stored as data', function () {
    expect(DB::table('order_fulfillment_statuses')->where('code', 'supplier_confirmation_pending')->value('label'))
        ->toBe('Vendor confirmation pending');
});

it('serves the Vendor portal and staff pages at vendor addresses', function () {
    expect(route('supplier.login', absolute: false))->toBe('/vendor/login')
        ->and(route('admin.suppliers.index', absolute: false))->toBe('/admin/vendors')
        ->and(route('admin.supplier-payables.index', absolute: false))->toBe('/admin/vendor-payables');
});

it('sends an old supplier address to its vendor equivalent, query kept', function (string $old, string $new) {
    $this->get($old)->assertStatus(301)->assertRedirect($new);
})->with([
    'portal page' => ['/supplier/login', '/vendor/login'],
    'portal root' => ['/supplier', '/vendor'],
    'staff list with filters' => ['/admin/suppliers?status=active', '/admin/vendors?status=active'],
    'staff record' => ['/admin/suppliers/01JABCDEF/kyc', '/admin/vendors/01JABCDEF/kyc'],
    'staff finance page' => ['/admin/supplier-payables', '/admin/vendor-payables'],
    'product vendors' => ['/admin/product-suppliers/suppliers', '/admin/product-vendors/vendors'],
]);

it('calls the storefront order list Storefront Orders', function () {
    expect(__('nav.store_orders', [], 'en'))->toBe('Storefront Orders')
        ->and(__('nav.store_orders', [], 'bn'))->toBe('স্টোরফ্রন্ট অর্ডার');
});
