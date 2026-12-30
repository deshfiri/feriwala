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
    $inline = collect(searchHintScreens())
        ->filter(fn (string $source): bool => preg_match('/^\s*inlineFilters$/m', $source) === 1)
        ->map(fn (string $source): string => Str::match("/searchPlaceholder=\{t\('common\.search\.([a-z_]+)'/", $source))
        ->all();

    // 224px wide, or 152px beside filters kept in its own row. Bangla letters
    // are narrower, and a joined letter counts as several.
    $tooLong = collect(trans('common.search', locale: $locale))
        ->filter(fn (string $hint, string $name): bool => Str::length($hint) > (in_array($name, $inline, true) ? 15 : 22) + ($locale === 'bn' ? 7 : 0))
        ->all();

    expect($inline)->not->toBeEmpty()->and($tooLong)->toBe([]);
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
