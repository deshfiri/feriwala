<?php

use Illuminate\Support\Arr;

/*
 * In Bangla, Banij is always বণিজ (D101): বণিজের, বণিজে, বণিজকে. It had been written
 * বানিজ and বণিক, a merchant, in 84 places (2026-12-29).
 */

it('spells Banij the same in every Bangla line', function () {
    $misspelt = [];

    foreach (glob(lang_path('bn/*.php')) ?: [] as $file) {
        foreach (Arr::dot(require $file) as $key => $line) {
            // বাণিজ্য, trade, is a word of its own.
            if (is_string($line) && preg_match('/বানিজ|বণিক|বনিজ|বনিক|বাণিজ(?!্য)/u', $line) === 1) {
                $misspelt[] = basename($file, '.php').'.'.$key;
            }
        }
    }

    expect($misspelt)->toBe([]);
});
