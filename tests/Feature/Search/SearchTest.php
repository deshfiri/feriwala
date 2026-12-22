<?php

use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Queries\VendorSearch;
use App\Support\Search\Search;
use Illuminate\Support\Facades\DB;

/*
 * Every search box reads what was typed the same way (Project Owner,
 * 2026-12-22): any case, any order, Bangla digits, numbers and references
 * however they are written.
 */

beforeEach(function () {
    DB::statement('CREATE TEMPORARY TABLE search_rows (id serial primary key, name text, email text, reference text, mobile text, details jsonb)');
    DB::table('search_rows')->insert([
        ['name' => 'Karim Uddin', 'email' => 'karim@example.com', 'reference' => 'ORD-260126-ABCD', 'mobile' => '+8801712345678', 'details' => json_encode(['note' => 'Navy cotton panjabi', 'phone' => '01712-345678'])],
        ['name' => 'Salma Akter', 'email' => 'salma@shop.test', 'reference' => 'ORD-260127-WXYZ', 'mobile' => '01898765432', 'details' => json_encode(['note' => 'Red saree 100%', 'phone' => null])],
        ['name' => 'Rahim_Mia', 'email' => 'rahim@gadgets.test', 'reference' => 'TKT-261211-3PN5', 'mobile' => null, 'details' => json_encode(['note' => 'Power bank', 'phone' => '8801511122233'])],
    ]);
});

/** @return list<string> */
function searchFinds(string $typed): array
{
    $query = DB::table('search_rows');

    Search::in($query, $typed, [
        Search::text('name'),
        Search::text('email'),
        Search::text('details->note'),
        Search::code('reference'),
        Search::phone('mobile'),
        Search::phone("details->>'phone'"),
    ]);

    return $query->orderBy('id')->pluck('name')->all();
}

it('finds a row however what is in it was typed', function (string $typed, array $found) {
    expect(searchFinds($typed))->toBe($found);
})->with([
    'a name in small letters' => ['karim', ['Karim Uddin']],
    'words in another order' => ['akter salma', ['Salma Akter']],
    'two fields at once' => ['karim navy', ['Karim Uddin']],
    'part of an email' => ['@gadgets', ['Rahim_Mia']],
    'a reference as written' => ['ORD-260126-ABCD', ['Karim Uddin']],
    'a reference without dashes' => ['ord260126abcd', ['Karim Uddin']],
    'a reference spaced out' => ['260127 wxyz', ['Salma Akter']],
    'a reference with Bangla digits' => ['ORD-২৬০১২৭', ['Salma Akter']],
    'a mobile as people write it' => ['01712-345678', ['Karim Uddin']],
    'a mobile with the country code' => ['+880 1898 765432', ['Salma Akter']],
    'a mobile stored without a plus' => ['01511122233', ['Rahim_Mia']],
    'the end of a mobile' => ['345678', ['Karim Uddin']],
    'a name and a number' => ['salma 01898', ['Salma Akter']],
    'a word inside a JSON field' => ['power', ['Rahim_Mia']],
]);

it('takes % and _ as what they are, and finds nobody rather than everybody', function () {
    expect(searchFinds('100%'))->toBe(['Salma Akter'])
        ->and(searchFinds('rahim_'))->toBe(['Rahim_Mia'])
        ->and(searchFinds('%'))->toBe(['Salma Akter'])
        ->and(searchFinds('karim 01898'))->toBe([])
        ->and(searchFinds('nobody'))->toBe([])
        ->and(searchFinds('   '))->toBe(['Karim Uddin', 'Salma Akter', 'Rahim_Mia']);
});

it('finds a vendor by their ID, its last six digits, their names, email and mobile', function () {
    $vendor = Supplier::factory()->create();
    DB::statement('ALTER TABLE suppliers DISABLE TRIGGER suppliers_locked_columns');
    DB::table('suppliers')->where('id', $vendor->id)->update(['reference' => 'BNJ-V-1226-000012', 'business_name' => 'Rupa Traders', 'contact_person_name' => 'Rupa Begum', 'email' => 'rupa@traders.test', 'mobile' => '+8801612345678']);
    DB::statement('ALTER TABLE suppliers ENABLE TRIGGER suppliers_locked_columns');
    Supplier::factory()->create(['business_name' => 'Other Vendor']);

    $finds = fn (string $typed) => DB::table('suppliers')->whereIn('id', app(VendorSearch::class)->ids($typed))->pluck('business_name')->all();

    foreach (['BNJ-V-1226-000012', 'bnjv1226000012', '000012', '12', '০০০০১২', 'rupa traders', 'begum', 'rupa@traders', '01612-345678', '+880 1612 345678', 'rupa 01612'] as $typed) {
        expect($finds($typed))->toBe(['Rupa Traders'], $typed);
    }
});
