<?php

namespace App\Domain\Website;

use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Website\Models\Website;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A storefront's own brand colour, worked out the way the storefront itself
 * works it out (banij_storefront `Theme` and `LogoPalette`), so what Banij
 * sends in the shop's name — its emails — wears the colour the shop's pages do.
 *
 * A primary colour the Partner picked is used as it is. One still at the
 * column's untouched default was never picked: the storefront then takes the
 * most vivid colour of the shop's logo, and failing that its own default. The
 * logo is read from Banij's own storage, scaled down, and remembered per file,
 * so a message never waits on it twice.
 */
class StorefrontColour
{
    /** The storefront's own colour when nothing else gives one. */
    public const DEFAULT_PRIMARY = '#e5252a';

    /** A primary still at one of these was never picked. */
    private const UNCHOSEN_PRIMARY = ['#111111', '#1f2937'];

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_PIXELS = 16_000_000;

    public function __construct(protected ManagedStorage $storage) {}

    /** The `#rrggbb` the storefront shows as its brand colour. */
    public function primaryFor(Website $website): string
    {
        $picked = preg_match('/^#[0-9a-fA-F]{6}$/', $website->primary_color) === 1
            ? strtolower($website->primary_color)
            : null;

        if ($picked !== null && ! in_array($picked, self::UNCHOSEN_PRIMARY, true)) {
            return $picked;
        }

        $path = $website->logo_path;

        if (! is_string($path) || $path === '') {
            return self::DEFAULT_PRIMARY;
        }

        /** @var string|false $remembered */
        $remembered = Cache::remember('website:logo-colour:v1:'.sha1($path), now()->addDays(30), function () use ($path) {
            try {
                $bytes = $this->storage->diskForPath($path, StorageVisibility::Public)->get($path);
            } catch (Throwable) {
                return false;
            }

            return is_string($bytes) && $bytes !== '' && strlen($bytes) <= self::MAX_BYTES
                ? (self::fromLogo($bytes) ?? false)
                : false;
        });

        return is_string($remembered) ? $remembered : self::DEFAULT_PRIMARY;
    }

    /** White or near-black, whichever reads better on `$hex` (WCAG relative luminance). */
    public static function textOn(string $hex): string
    {
        $channel = function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $hex = ltrim($hex, '#');
        $luminance = 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));

        return $luminance > 0.45 ? '#111827' : '#ffffff';
    }

    /**
     * The main colour of an image's bytes (PNG, JPEG, WebP, GIF or SVG):
     * vivid colours grouped by hue, the biggest and most saturated group
     * winning, white and grey backgrounds never; a logo with no colour at all
     * gives its dark ink.
     */
    public static function fromLogo(string $bytes): ?string
    {
        $head = ltrim(substr($bytes, 0, 1024));
        $samples = str_starts_with($head, '<') && stripos($bytes, '<svg') !== false
            ? self::svgColours($bytes)
            : self::rasterPixels($bytes);

        if ($samples === []) {
            return null;
        }

        $groups = [];
        $dark = ['n' => 0, 'shades' => []];

        foreach ($samples as $rgb) {
            [$h, $s, $l] = self::hsl($rgb);

            if ($s >= 0.25 && $l >= 0.12 && $l <= 0.9) {
                $bin = (int) floor($h / 20) % 18;
                $groups[$bin] ??= ['n' => 0, 'score' => 0.0, 'shades' => []];
                $groups[$bin]['n']++;
                $groups[$bin]['score'] += 0.4 + $s;
                self::tally($groups[$bin]['shades'], $rgb);
            } elseif ($l < 0.35) {
                $dark['n']++;
                self::tally($dark['shades'], $rgb);
            }
        }

        $total = count($samples);
        $groups = array_values(array_filter($groups, static fn (array $group): bool => $group['n'] >= max(1, $total * 0.01)));

        if ($groups === []) {
            return $dark['n'] >= max(1, $total * 0.02) ? self::commonest($dark['shades']) : null;
        }

        usort($groups, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return self::commonest($groups[0]['shades']);
    }

    /**
     * Every colour an SVG names, one sample per mention.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function svgColours(string $svg): array
    {
        $samples = [];

        if (preg_match_all('/#([0-9a-f]{6}|[0-9a-f]{3})(?![0-9a-z])/i', $svg, $matches)) {
            foreach ($matches[1] as $hex) {
                $hex = strlen($hex) === 3 ? $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2] : $hex;
                $samples[] = [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
            }
        }

        if (preg_match_all('/rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/i', $svg, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $colour) {
                $samples[] = [min(255, (int) $colour[1]), min(255, (int) $colour[2]), min(255, (int) $colour[3])];
            }
        }

        return $samples;
    }

    /**
     * The visible pixels of a raster image, scaled down to 64×64 first.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function rasterPixels(string $bytes): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [];
        }

        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return [];
        }

        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return [];
        }

        $side = 64;
        $small = imagecreatetruecolor($side, $side);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        $clear = imagecolorallocatealpha($small, 0, 0, 0, 127);

        if ($clear !== false) {
            imagefill($small, 0, 0, $clear);
        }

        imagecopyresampled($small, $source, 0, 0, 0, 0, $side, $side, imagesx($source), imagesy($source));

        $pixels = [];

        for ($y = 0; $y < $side; $y++) {
            for ($x = 0; $x < $side; $x++) {
                $colour = imagecolorat($small, $x, $y);

                if ($colour === false || (($colour >> 24) & 0x7F) > 80) {
                    continue; // mostly transparent
                }

                $pixels[] = [($colour >> 16) & 0xFF, ($colour >> 8) & 0xFF, $colour & 0xFF];
            }
        }

        return $pixels;
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $rgb
     * @return array{0: float, 1: float, 2: float} hue 0–360, saturation and lightness 0–1
     */
    private static function hsl(array $rgb): array
    {
        [$r, $g, $b] = [$rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255];
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;

        if ($d < 1e-9) {
            return [0.0, 0.0, $l];
        }

        $s = $d / (1 - abs(2 * $l - 1));
        $h = match ($max) {
            $r => 60 * fmod(($g - $b) / $d + 6, 6),
            $g => 60 * (($b - $r) / $d + 2),
            default => 60 * (($r - $g) / $d + 4),
        };

        return [$h, min(1.0, $s), $l];
    }

    /**
     * Tally a sample under its shade (5 bits a channel), keeping the sum for the average.
     *
     * @param  array<int, array{0: int, 1: int, 2: int, 3: int}>  $shades
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private static function tally(array &$shades, array $rgb): void
    {
        $key = (($rgb[0] >> 3) << 10) | (($rgb[1] >> 3) << 5) | ($rgb[2] >> 3);
        $shades[$key] ??= [0, 0, 0, 0];
        $shades[$key][0] += $rgb[0];
        $shades[$key][1] += $rgb[1];
        $shades[$key][2] += $rgb[2];
        $shades[$key][3]++;
    }

    /** @param  array<int, array{0: int, 1: int, 2: int, 3: int}>  $shades */
    private static function commonest(array $shades): string
    {
        $best = null;

        foreach ($shades as $shade) {
            if ($best === null || $shade[3] > $best[3]) {
                $best = $shade;
            }
        }

        if ($best === null) {
            return self::DEFAULT_PRIMARY;
        }

        return sprintf('#%02x%02x%02x', ...array_map(
            static fn (int|float $channel): int => max(0, min(255, (int) floor($channel / $best[3] + 0.5))),
            [$best[0], $best[1], $best[2]],
        ));
    }
}
