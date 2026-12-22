<?php

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Package\Enums\PackageFeature;
use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;

/*
 * It is called Partner Selling everywhere: in what people read, in the code,
 * in the database and in the guides (D108). The old word, spelt in two halves
 * here so this file is not one of the places it is found, is left only in the
 * migration that renames it and the mobile app's two old addresses.
 */

function partnerSellingOldWord(): string
{
    return 'drop'.'ship';
}

it('says Partner Selling in every label a screen or message takes from the code', function () {
    expect(SalesChannel::PartnerSelling->label())->toBe('Partner Selling')
        ->and(PackageFeature::PartnerSellingEnabled->label())->toBe('Partner Selling')
        ->and(PermissionModule::PartnerSelling->label())->toBe('Partner Selling');
});

it('never says the old name in any text, in English or Bangla', function () {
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

it('never uses the old name anywhere in Banij, but where it is renamed and the app has its old addresses', function () {
    $allowed = [
        'database/migrations/2027_02_27_100000_rename_'.partnerSellingOldWord().'ping_to_partner_selling.php',
        'routes/mobile/catalog.php',
        'requirements/04-decisions.md',
        'MOBILE_PARTNER_WEBSITES.md',
    ];

    $found = [];

    foreach ((new Finder)->files()->in(base_path())->exclude(['vendor', 'node_modules', 'storage', 'bootstrap/cache', 'public', 'build', 'storefront/vendor', '.git', 'resources/js/actions', 'resources/js/routes'])->ignoreDotFiles(false)->notPath('#^\.(git|idea|vscode)/#') as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());

        if (! in_array($path, $allowed, true) && stripos($file->getContents(), partnerSellingOldWord()) !== false) {
            $found[] = $path;
        }
    }

    expect($found)->toBe([]);
});

it('has the Partner Selling catalogue at its own address', function () {
    $partner = testBusinessAccount()->owner;

    expect(route('catalog.partner-selling.index', absolute: false))->toBe('/catalog/partner-selling')
        ->and(route('catalog.partner-selling.show', 'some-product', absolute: false))->toBe('/catalog/partner-selling/some-product');

    $this->actingAs($partner)->get('/catalog/'.partnerSellingOldWord().'ping')->assertNotFound();
});
