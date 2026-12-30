<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * A screen says what it needs in a few words (owner, 2026-12-30). A rule
 * somebody needs once is behind the info mark beside its title or label
 * (`info`), and what only repeats the title is not written at all.
 */

/**
 * The lines drawn under a title, a label or a control: `description`, `hint`,
 * `help` and `subtitle`, by the key they are written as.
 *
 * @return array<string, string> the first screen each is on, by key
 */
function visibleHelpLines(): array
{
    $lines = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        if (! str_ends_with($file->getFilename(), '.tsx') || str_contains($file->getFilename(), '.test.')) {
            continue;
        }

        preg_match_all("/\b(?:description|hint|help|subtitle)=\{\s*t\(\s*'([\w.]+)'/", $file->getContents(), $found);

        foreach ($found[1] as $key) {
            $lines[$key] ??= $file->getRelativePathname();
        }
    }

    return $lines;
}

/** What somebody must read before they act, or while they wait: it stays on the screen, whole. */
const HELP_THAT_STAYS_WHOLE = [
    'access.staff.delete_description',
    'fraud.settings.privacy_hint',
    'orders.wholesale_cancel.help',
    'payments.manual.help',
    'security.sessions.sign_out_others_description',
    'storefront_profit.exchange_review.correction.body',
    'website.index.setup_pending_body',
];

it('keeps the line under a title or a field to one short sentence', function (string $locale) {
    $tooLong = collect(visibleHelpLines())
        ->except(HELP_THAT_STAYS_WHOLE)
        ->filter(fn (string $screen, string $key): bool => is_string($line = trans($key, locale: $locale)) && Str::length($line) > 100)
        ->all();

    expect(visibleHelpLines())->not->toBeEmpty()
        ->and($tooLong)->toBe([], 'Shorten these, or move them behind the info mark (`info`).');
})->with(['en', 'bn']);
