<?php

namespace App\Support\Localization;

use JsonSerializable;

/**
 * Every line of the interface in one language, as the page is given it.
 *
 * An object and not an array on purpose: Inertia looks inside every array it
 * sends for props to resolve, all 13,000 lines of this one. This it hands over
 * as it is.
 */
final readonly class InterfaceLines implements JsonSerializable
{
    /** @param array<string, mixed> $lines */
    public function __construct(private array $lines) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->lines;
    }

    /**
     * What a browser remembers these lines by. It changes with the language and
     * with any change to the files, so nobody is left with the words of before.
     */
    public static function key(string $locale): string
    {
        $files = '';

        foreach (array_unique([Locale::default()->value, $locale]) as $language) {
            foreach (glob(lang_path($language).'/*.php') ?: [] as $file) {
                $files .= $file.filemtime($file).filesize($file);
            }
        }

        return "translations-{$locale}-".hash('xxh3', $files);
    }
}
