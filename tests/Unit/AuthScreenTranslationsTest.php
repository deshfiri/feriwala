<?php

use Illuminate\Support\Arr;

/**
 * Every line of one language file, keyed by its dotted path.
 *
 * @return array<string, string>
 */
function authScreenTranslationLines(string $locale, string $file): array
{
    return Arr::dot([$file => require dirname(__DIR__, 2)."/lang/{$locale}/{$file}.php"]);
}

/**
 * The literal keys the sign-in, registration and recovery pages pass to `t()`,
 * mapped to the pages that use them.
 *
 * @return array<string, list<string>>
 */
function authScreenTranslationKeysUsed(): array
{
    $pages = glob(dirname(__DIR__, 2).'/resources/js/pages/auth/*.tsx') ?: [];

    $used = [];

    foreach ($pages as $page) {
        preg_match_all(
            "/\bt\(\s*'((?:auth|supplier)\.[a-z_.]+)'/",
            (string) file_get_contents($page),
            $matches,
        );

        foreach ($matches[1] as $key) {
            $used[$key][] = basename($page);
        }
    }

    return $used;
}

it('keeps a language file identical in shape between English and Bangla', function (string $file) {
    $english = authScreenTranslationLines('en', $file);
    $bangla = authScreenTranslationLines('bn', $file);

    expect(array_keys(array_diff_key($english, $bangla)))->toBe([])
        ->and(array_keys(array_diff_key($bangla, $english)))->toBe([]);
})->with(['auth', 'supplier']);

it('has a line for every key the sign-in, registration and recovery pages ask for', function () {
    $lines = array_merge(
        authScreenTranslationLines('en', 'auth'),
        authScreenTranslationLines('en', 'supplier'),
    );

    expect(array_diff_key(authScreenTranslationKeysUsed(), $lines))->toBe([]);
});

it('names the sign-in page of every panel in both languages', function () {
    $screen = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/sign-in-portal.ts');
    preg_match('/SignInPortal = ([^;]+);/', $screen, $type);
    preg_match_all("/'([a-z]+)'/", $type[1], $portals);

    foreach (['en', 'bn'] as $locale) {
        $headings = (require dirname(__DIR__, 2)."/lang/{$locale}/auth.php")['login']['heading'];

        // One each, and no two alike: the name is how people tell them apart.
        expect(array_keys($headings))->toBe($portals[1])
            ->and(array_unique($headings))->toHaveCount(3);
    }
});
