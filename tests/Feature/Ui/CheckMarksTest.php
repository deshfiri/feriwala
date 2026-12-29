<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/*
 * Every radio button and tick box wears Banij's own mark (owner, 2026-12-25).
 *
 * A browser draws its own radio and tick box, and tinting it with
 * `accent-color` still left a dark ring round the dot and a heavy dark tick.
 * One rule in app.css now draws them all: a grey outline when empty, a solid
 * brand fill with a white dot, tick or dash when chosen. These checks fail if
 * that rule goes, or if a screen asks the browser to draw its own again.
 */

function checkMarksStylesheet(): string
{
    return File::get(resource_path('css/app.css'));
}

it('draws every radio button and tick box itself, in the brand colour', function () {
    $css = checkMarksStylesheet();

    expect($css)
        ->toContain("input:where([type='radio'], [type='checkbox']):not(.sr-only) {\n        appearance: none;")
        ->toMatch('/:checked,\s*\[type=\'checkbox\'\]:indeterminate\s*\)\s*\{\s*border-color: var\(--brand\);\s*background-color: var\(--brand\);/')
        ->toContain('color: var(--brand-foreground);');
});

it('never draws a radio group with nothing chosen yet as chosen', function () {
    // To a browser each radio of such a group is `:indeterminate`: "Paid" and
    // "Not paid" both looked selected (owner, 2026-12-30).
    $css = (string) preg_replace('#/\*.*?\*/#s', '', checkMarksStylesheet());

    expect(preg_match_all('/:indeterminate/', $css))->toBeGreaterThan(0)
        ->and(preg_match_all("/(?<!\[type='checkbox'\])(?<!\[type='checkbox'\]:not\(\.sr-only\)):indeterminate/", $css))->toBe(0);
});

it('fills a part-ticked Checkbox like a ticked one, never an ink tick on white', function () {
    expect(checkMarksStylesheet())
        ->toMatch("/\[data-slot='checkbox'\]\[data-state='indeterminate'\]\s*\{\s*border-color: var\(--primary\);\s*background-color: var\(--primary\);\s*color: var\(--primary-foreground\);/");
});

it('colours the tick beside a chosen menu or list option with the brand', function () {
    expect(checkMarksStylesheet())
        ->toMatch("/\[data-slot='select-item-indicator'\] svg\s*\{\s*color: var\(--brand\);/");
});

it('never hands a radio button or tick box back to the browser to draw', function () {
    $offenders = collect(File::allFiles(resource_path('js')))
        ->filter(fn (SplFileInfo $file): bool => in_array($file->getExtension(), ['ts', 'tsx'], true))
        ->reject(fn (SplFileInfo $file): bool => str_contains($file->getFilename(), '.test.'))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/appearance-auto|appearance:\s*[\'"]?auto/', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
