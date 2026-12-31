<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * A search box says what it searches ("Search orders"), and is never cut off
 * (owner, 2026-12-30). The hints are one shared set, `common.search`; what can
 * be typed goes in `searchHelp`, or in the box's `title`.
 */

/**
 * The screens that draw a list with a search box over it.
 *
 * @return array<string, string> their source, by path
 */
function searchHintScreens(): array
{
    $screens = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        $source = $file->getContents();

        if (str_ends_with($file->getFilename(), '.tsx')
            && ! str_contains($file->getFilename(), '.test.')
            && preg_match('/<DataTable\s/', $source) === 1
            && ! str_contains($source, 'searchable={false}')) {
            $screens[$file->getRelativePathname()] = $source;
        }
    }

    return $screens;
}

it('says on every list what its search box searches, from the shared hints', function () {
    $screens = searchHintScreens();

    expect(count($screens))->toBeGreaterThan(60)
        ->and(array_keys(array_filter(
            $screens,
            fn (string $source): bool => preg_match("/\bsearchPlaceholder=\{t\('common\.search\.[a-z_]+'\)\}/", $source) !== 1,
        )))->toBe([]);
});

it('keeps every hint short enough for the narrowest box', function (string $locale) {
    // 224px wide: a list with filters keeps its search at 320px (D155), one
    // without may be this narrow. Bangla letters are narrower, and a joined
    // letter counts as several.
    $hints = collect(trans('common.search', locale: $locale));
    $tooLong = $hints
        ->filter(fn (string $hint): bool => Str::length($hint) > 22 + ($locale === 'bn' ? 7 : 0))
        ->all();

    expect($hints)->not->toBeEmpty()->and($tooLong)->toBe([]);
})->with(['en', 'bn']);

it('never says there is nothing yet to somebody whose search found nothing', function () {
    // A `ListEmptyState` tells the two apart; so does a page that asks whether
    // the list is narrowed (owner, 2026-12-30).
    $wrong = array_filter(searchHintScreens(), function (string $source): bool {
        preg_match_all('/emptyState=\{\s*<EmptyState\b(.*?)\n\s*\/>/s', $source, $plain);

        return collect($plain[1])->contains(fn (string $props): bool => preg_match('/\bfiltered\b|[sS]earch !==|Filters\.status/', $props) !== 1);
    });

    expect(array_keys($wrong))->toBe([]);
});
