<?php

use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\RestrictionEvents;
use Illuminate\Support\Arr;

/*
 * Every word of the restriction system in English and in Bangla (D137): the
 * whole restriction file key for key, each feature's name, and each notice.
 * A missing Bangla line would show English inside a Bangla screen.
 */

/** @return array<string, string> */
function restrictionLines(string $locale, string $file): array
{
    return Arr::dot(require lang_path("{$locale}/{$file}.php"));
}

it('has the same restriction lines in English and Bangla, none left in English', function () {
    $en = restrictionLines('en', 'restriction');
    $bn = restrictionLines('bn', 'restriction');

    expect(array_keys($bn))->toEqualCanonicalizing(array_keys($en));

    foreach ($en as $key => $line) {
        // Separators and placeholders alone may read the same in both.
        if (preg_replace('/[:\w]+|[\s,()·]/u', '', $line) === '' || str_starts_with($key, 'notice.')) {
            continue;
        }

        expect($bn[$key])->not->toBe($line, "restriction.{$key} is still English in Bangla");
    }
});

it('names every feature and every length in both languages', function () {
    foreach (['en', 'bn'] as $locale) {
        $status = require lang_path("{$locale}/status.php");
        $lines = require lang_path("{$locale}/restriction.php");

        foreach (RestrictedFeature::cases() as $feature) {
            expect($status['restricted_feature'][$feature->value] ?? null)->toBeString("{$locale}: no name for {$feature->value}")
                ->and($lines['features'][$feature->value] ?? null)->toBeString("{$locale}: no line for {$feature->value}");
        }

        foreach (RestrictionLength::cases() as $length) {
            expect($lines['lengths'][$length->value] ?? null)->toBeString();
        }
    }
});

it('words every restriction notice in both languages', function () {
    foreach (['en', 'bn'] as $locale) {
        $events = (require lang_path("{$locale}/notification.php"))['events'];

        foreach ([RestrictionEvents::APPLIED, RestrictionEvents::EXTENDED, RestrictionEvents::CHANGED, RestrictionEvents::REMOVED, RestrictionEvents::EXPIRED] as $event) {
            expect($events[$event]['title'] ?? null)->toBeString()
                ->and($events[$event]['description'] ?? '')->toContain(':features');
        }

        $errors = require lang_path("{$locale}/errors.php");
        expect($errors['kinds']['feature_restricted']['title'] ?? null)->toBeString();
    }
});

it('never calls the support tickets Banij Care', function () {
    foreach (['en', 'bn'] as $locale) {
        expect(file_get_contents(lang_path("{$locale}/restriction.php")))->not->toContain('Banij Care')->not->toContain('কেয়ার');
    }
});
