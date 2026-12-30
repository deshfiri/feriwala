<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * An empty box says what goes in it (owner, 2026-12-31), from one shared set in
 * both languages. That every box has one is checked in
 * resources/js/components/placeholder-everywhere.test.ts.
 */

/** @return array<string, string> */
function placeholderLines(string $locale): array
{
    return require lang_path("{$locale}/placeholder.php");
}

it('has every line in both languages', function () {
    expect(array_keys(placeholderLines('bn')))->toBe(array_keys(placeholderLines('en')));
});

it('has every line a screen asks for', function () {
    $asked = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        preg_match_all("/'placeholder\.([a-z_]+)'/", $file->getContents(), $found);
        $asked = [...$asked, ...$found[1]];
    }

    $asked = array_values(array_unique($asked));
    $lines = array_keys(placeholderLines('en'));

    expect($asked)->not->toBeEmpty()
        ->and(array_values(array_diff($asked, $lines)))->toBe([], 'Not written in lang/en/placeholder.php.')
        ->and(array_values(array_diff($lines, $asked)))->toBe([], 'No screen uses these any more.');
});

it('keeps every line short enough for a narrow box', function (string $locale) {
    $tooLong = collect(placeholderLines($locale))
        ->filter(fn (string $line): bool => Str::length($line) > ($locale === 'bn' ? 44 : 38))
        ->all();

    expect($tooLong)->toBe([]);
})->with(['en', 'bn']);
