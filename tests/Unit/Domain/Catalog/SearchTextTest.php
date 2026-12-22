<?php

use App\Domain\Catalog\Search\SearchText;

it('hears one word however it is spelt', function (array $spellings) {
    $sounds = array_unique(array_map(fn (string $word) => SearchText::sound(SearchText::latin($word)), $spellings));

    expect($sounds)->toHaveCount(1);
})->with([
    'watch' => [['ঘড়ি', 'ghori', 'ghoree', 'gori']],
    'shoes' => [['জুতা', 'juta', 'joota', 'jootaa']],
    'saree' => [['শাড়ি', 'sari', 'saree', 'shari', 'sharee']],
    'phone' => [['phone', 'fone', 'fon']],
]);

it('writes Bangla the way people type it', function (string $bangla, string $latin) {
    expect(SearchText::latin($bangla))->toBe($latin);
})->with([
    ['ঘড়ি', 'ghori'], ['জুতা', 'juta'], ['ব্যাগ', 'bag'], ['কাপড়', 'kapor'], ['শার্ট', 'shart'], ['মোবাইল', 'mobail'],
    // The same letter, written as one sign and as two.
    ["\u{0998}\u{09DC}\u{09BF}", 'ghori'],
]);

it('reads what was typed as words, in the singular and without the small ones', function (string $typed, array $words) {
    expect(SearchText::typed($typed))->toBe($words);
})->with([
    ['Shoes for Men', ['shoe', 'men']],
    ['ঘড়ি দাম কত', ['ঘড়ি']],
    ['Power-Bank ২০০০০mAh', ['power', 'bank', '20000mah']],
    ['watches, glasses & batteries', ['watch', 'glass', 'battery']],
    // Small words are all there is: then they are what is looked for.
    ['the', ['the']],
    ['%', []],
]);

it('counts two letters the wrong way round as one mistake', function () {
    expect(SearchText::apart('hosue', 'house'))->toBe(1)
        ->and(SearchText::apart('hedphone', 'headphone'))->toBe(1)
        ->and(SearchText::apart('shirt', 'skirts'))->toBe(2);
});
