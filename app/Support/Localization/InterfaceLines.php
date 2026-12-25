<?php

namespace App\Support\Localization;

use Illuminate\Support\Facades\File;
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

    /**
     * The lines of one language. Missing lines fall back to English rather than
     * showing a raw key to anybody (D6).
     */
    public static function for(string $locale): self
    {
        $fallback = self::read(Locale::default()->value);

        if ($locale === Locale::default()->value) {
            return new self($fallback);
        }

        return new self(array_replace_recursive($fallback, self::read($locale)));
    }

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

    /**
     * The language a key is for, while it is still today's key for it: an
     * address to the lines of before is answered with nothing.
     */
    public static function localeOfKey(string $key): ?string
    {
        foreach (Locale::cases() as $locale) {
            if (hash_equals(self::key($locale->value), $key)) {
                return $locale->value;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function read(string $locale): array
    {
        $path = lang_path($locale);

        if (! File::isDirectory($path)) {
            return [];
        }

        $lines = [];

        foreach (File::files($path) as $file) {
            if ($file->getExtension() === 'php') {
                $lines[$file->getFilenameWithoutExtension()] = require $file->getPathname();
            }
        }

        return $lines;
    }
}
