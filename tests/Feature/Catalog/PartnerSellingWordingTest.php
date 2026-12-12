<?php

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Package\Enums\PackageFeature;
use Illuminate\Support\Arr;

/*
 * What Banij calls selling Banij's products on a partner's own website is
 * "Partner Selling", everywhere a person reads it. "dropshipping" survives only
 * as a code name and a stored value, which nobody sees.
 */

it('says Partner Selling in every label a screen or message takes from the code', function () {
    expect(SalesChannel::Dropshipping->label())->toBe('Partner Selling')
        ->and(PackageFeature::DropshippingEnabled->label())->toBe('Partner Selling')
        ->and(PermissionModule::Dropshipping->label())->toBe('Partner Selling');
});

it('never says dropshipping in any text, in English or Bangla', function () {
    $offending = [];

    foreach (['en', 'bn'] as $locale) {
        foreach (glob(lang_path($locale.'/*.php')) ?: [] as $file) {
            foreach (Arr::dot((array) require $file) as $key => $value) {
                if (is_string($value) && preg_match('/drop\s*-?\s*ship|ড্রপ\s*শিপ/iu', $value) === 1) {
                    $offending[] = $locale.'/'.basename($file).': '.$key;
                }
            }
        }
    }

    expect($offending)->toBe([]);
});

it('keeps the old catalogue address working, sending it to the partner-selling one', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)->get('/catalog/dropshipping')->assertRedirect('/catalog/partner-selling');
    $this->actingAs($partner)->get('/catalog/dropshipping/some-product')->assertRedirect('/catalog/partner-selling/some-product');

    expect(route('catalog.dropshipping.index', absolute: false))->toBe('/catalog/partner-selling');
});
