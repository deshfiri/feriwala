<?php

/**
 * The ready-made reasons (resources/js/lib/reasons.ts): one list per kind of
 * decision, every reason written in both languages, and every place that asks
 * for a reason pointing at a list that exists — so no action falls back to a
 * general list that does not fit it.
 */
function reasonPresets(): array
{
    $ts = (string) file_get_contents(resource_path('js/lib/reasons.ts'));
    $body = substr($ts, (int) strpos($ts, 'REASON_PRESETS'));
    $body = substr($body, 0, (int) strpos($body, "\n};"));
    preg_match_all('/^    ([a-z_]+): \[\n((?:        \'[a-z_]+\',\n)+)    \],/m', $body, $matches, PREG_SET_ORDER);

    $presets = [];

    foreach ($matches as [, $context, $keys]) {
        preg_match_all("/'([a-z_]+)'/", $keys, $found);
        $presets[$context] = $found[1];
    }

    return $presets;
}

it('writes every ready-made reason in English and Bangla, as a sentence', function () {
    $presets = reasonPresets();
    expect(count($presets))->toBeGreaterThan(50);

    foreach (['en', 'bn'] as $locale) {
        $items = (require lang_path("{$locale}/reasons.php"))['items'];

        foreach ($presets as $context => $keys) {
            expect(count($keys))->toBeGreaterThanOrEqual(3, "{$context} offers too few reasons");

            foreach ($keys as $key) {
                expect($items)->toHaveKey($key);
                // The server asks for at least ten characters.
                expect(mb_strlen((string) $items[$key]))->toBeGreaterThanOrEqual(10, "{$locale}: {$key}");
            }
        }
    }
});

it('points every reason field at a list made for it', function () {
    $presets = reasonPresets();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));
    $fields = 0;

    foreach ($files as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.tsx') || str_ends_with($file->getFilename(), '.test.tsx')) {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        preg_match_all('/<ReasonTextarea\b(.*?)\/>/s', $source, $tags);

        foreach ($tags[1] as $attributes) {
            $fields++;
            // Every field says which kind of decision it is for.
            expect(str_contains($attributes, 'context='))->toBeTrue($file->getFilename().' asks for a reason without saying which kind');

            preg_match('/context=(\{[^}]*\}|"[a-z_]+")/', $attributes, $context);
            $expression = $context[1] ?? '';

            // A dialog handing on the list its caller chose: the callers are checked below.
            if ($expression === '{context}') {
                continue;
            }

            // A plain name, or the names a ternary chooses between (after `?` and `:`).
            preg_match_all(str_starts_with($expression, '"') ? '/"([a-z_]+)"/' : "/[?:]\\s*'([a-z_]+)'/", $expression, $names);
            expect($names[1])->not->toBeEmpty();

            foreach ($names[1] as $name) {
                expect($presets)->toHaveKey($name);
            }
        }
    }

    expect($fields)->toBeGreaterThanOrEqual(85);
});

it('has every reason dialog opened with the list for its action', function () {
    $presets = reasonPresets();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));
    $dialogs = 0;

    foreach ($files as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.tsx') || str_ends_with($file->getFilename(), '.test.tsx')) {
            continue;
        }

        preg_match_all('/<ReasonDialog\b(.*?)\/>/s', (string) file_get_contents($file->getPathname()), $tags);

        foreach ($tags[1] as $attributes) {
            $dialogs++;
            preg_match('/context="([a-z_]+)"/', $attributes, $context);

            expect($context[1] ?? null)->not->toBeNull($file->getFilename().' opens a reason dialog without saying which kind');
            expect($presets)->toHaveKey($context[1]);
        }
    }

    expect($dialogs)->toBeGreaterThanOrEqual(6);
});
