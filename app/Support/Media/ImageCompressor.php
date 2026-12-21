<?php

namespace App\Support\Media;

use GdImage;
use Illuminate\Support\Facades\Log;

/**
 * Brings an uploaded photo under {@see self::TARGET_BYTES} before anything
 * stores it (D66).
 *
 * The browser already compresses before it uploads; this is the guarantee for
 * whatever arrives larger anyway — the mobile apps, an old cached page, a
 * browser that could not decode the file. A photo already under the target is
 * left exactly as it is, byte for byte, so a small logo or a sharp KYC scan
 * loses nothing.
 *
 * The format never changes: a JPEG stays a JPEG, a PNG stays a PNG (with its
 * transparency), a WebP stays a WebP. Every surface checks the type from the
 * file's own bytes against its own allow-list, and a quiet switch from PNG to
 * JPEG would fail a list that only takes PNG.
 *
 * Memory (2026-12-15, after a Learning Center thumbnail failed with "memory
 * exceeds"): a photo is opened straight from its file, never also held as a
 * string or a base64 copy; it is made smaller before it is turned upright, so
 * only the small copy is ever rotated; and before opening it, the memory it
 * needs is worked out from its size. When PHP cannot give that much — some
 * servers do not let the limit be raised — the photo is left as it is and the
 * reason logged, rather than the request failing outright.
 */
class ImageCompressor
{
    /** Nothing stored is larger than this: 2 MB. */
    public const TARGET_BYTES = 2 * 1024 * 1024;

    /** The longest side a compressed photo keeps, before any further shrinking. */
    public const MAX_DIMENSION = 2560;

    /** Below this longest side a photo stops shrinking and the smallest result is kept. */
    public const MIN_DIMENSION = 320;

    public const COMPRESSIBLE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @var list<int> JPEG and WebP qualities tried at each size, best first */
    protected const QUALITIES = [85, 78, 70, 62];

    protected const SHRINK_STEP = 0.8;

    /**
     * What GD holds per pixel of an opened photo, with room for its working
     * buffers: 4 bytes of colour, the rest overhead.
     */
    protected const BYTES_PER_PIXEL = 5;

    /** Headroom kept free for the rest of the request. */
    protected const HEADROOM_BYTES = 32 * 1024 * 1024;

    /** The most the limit is raised to while a photo is being compressed. */
    protected const RAISED_LIMIT = '1024M';

    protected static bool $warnedUnavailable = false;

    public function isAvailable(): bool
    {
        return function_exists('imagecreatefromstring')
            && function_exists('imagejpeg')
            && function_exists('imagepng')
            && function_exists('imagewebp');
    }

    public function needsCompression(int $bytes, string $mime): bool
    {
        return $bytes > self::TARGET_BYTES && in_array($mime, self::COMPRESSIBLE_TYPES, true);
    }

    /**
     * The compressed bytes, or null when the photo is left as it is: already
     * small enough, not a type this compresses, unreadable, too large for the
     * memory PHP can give, or the server has no image library.
     */
    public function compress(string $bytes, string $mime): ?string
    {
        if (! $this->needsCompression(strlen($bytes), $mime)) {
            return null;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'banij-compress-');

        try {
            file_put_contents($path, $bytes);

            return $this->compressFile($path, $mime);
        } finally {
            @unlink($path);
        }
    }

    /**
     * {@see compress()} for a photo already in a file — an upload — opened
     * straight from it, so the photo is never also held in memory as a string.
     */
    public function compressFile(string $path, string $mime): ?string
    {
        if (! is_file($path) || ! $this->needsCompression((int) filesize($path), $mime)) {
            return null;
        }

        if (! $this->isAvailable()) {
            if (! self::$warnedUnavailable) {
                self::$warnedUnavailable = true;
                Log::warning('Image compression skipped: the GD extension is not installed on this server.');
            }

            return null;
        }

        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        [$width, $height] = $size;
        $previousLimit = ini_get('memory_limit');

        try {
            if (! $this->makeRoomFor($width, $height)) {
                Log::warning('Image compression skipped: the photo needs more memory than PHP can give.', [
                    'width' => $width,
                    'height' => $height,
                    'needed_mb' => (int) ceil($this->memoryNeeded($width, $height) / 1048576),
                    'memory_limit' => ini_get('memory_limit'),
                ]);

                return null;
            }

            $image = $this->open($path, $mime);

            if (! $image instanceof GdImage) {
                return null;
            }

            return $this->encodeUnderTarget($image, $mime, $mime === 'image/jpeg' ? $this->orientation($path) : 1);
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
        }
    }

    /**
     * A small WebP copy of a photo in a file, upright, its longest side at most
     * `$side`; null when it cannot be opened within the memory there is.
     */
    public function thumbnail(string $path, string $mime, int $side): ?string
    {
        $size = $this->isAvailable() ? @getimagesize($path) : false;

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        $previousLimit = ini_get('memory_limit');

        try {
            $image = $this->makeRoomFor($size[0], $size[1]) ? $this->open($path, $mime) : null;

            if (! $image instanceof GdImage) {
                return null;
            }

            $scale = min(1.0, $side / max($size[0], $size[1]));
            $small = $this->resized($image, (int) round($size[0] * $scale), (int) round($size[1] * $scale), 'image/webp');

            imagepalettetotruecolor($small);

            return $this->encode($this->upright($small, $mime === 'image/jpeg' ? $this->orientation($path) : 1), 'image/webp', 80);
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
        }
    }

    /** What opening and shrinking a photo of this size takes, about. */
    public function memoryNeeded(int $width, int $height): int
    {
        $scale = min(1.0, self::MAX_DIMENSION / max($width, $height));
        $resized = (int) ($width * $scale * $height * $scale * 4);

        return (int) ($width * $height * self::BYTES_PER_PIXEL) + $resized;
    }

    /**
     * Whether the photo fits in memory, raising PHP's limit for it when it
     * does not and the server allows that.
     */
    protected function makeRoomFor(int $width, int $height): bool
    {
        // GD built into PHP holds the photo in PHP's own memory; a GD of the
        // system's own holds it outside, where PHP's limit does not reach.
        $needed = ($this->gdUsesPhpMemory() ? $this->memoryNeeded($width, $height) : 0) + self::HEADROOM_BYTES;

        if ($this->available() >= $needed) {
            return true;
        }

        @ini_set('memory_limit', self::RAISED_LIMIT);

        return $this->available() >= $needed;
    }

    /**
     * Whether this server's GD is the one built into PHP ("bundled (2.1.0
     * compatible)"), which keeps photos in PHP's memory, rather than the
     * system's own library. It differs from server to server, so GD is asked.
     */
    protected function gdUsesPhpMemory(): bool
    {
        return function_exists('gd_info') && str_contains(strtolower((string) (gd_info()['GD Version'] ?? '')), 'bundled');
    }

    /** Memory still free under PHP's limit; unlimited counts as plenty. */
    protected function available(): int
    {
        $limit = $this->bytes((string) ini_get('memory_limit'));

        return $limit < 0 ? PHP_INT_MAX : $limit - memory_get_usage(true);
    }

    protected function bytes(string $limit): int
    {
        $limit = trim($limit);

        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $number = (int) $limit;

        return match (strtolower(substr($limit, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    protected function open(string $path, string $mime): ?GdImage
    {
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };

        return $image instanceof GdImage ? $image : null;
    }

    /**
     * Shrink to the largest size and best quality that fits. Each size tries
     * every quality before the photo gets smaller; when nothing fits even at
     * the smallest size, the smallest result is returned — still far smaller
     * than what came in.
     */
    protected function encodeUnderTarget(GdImage $original, string $mime, int $orientation = 1): string
    {
        $width = imagesx($original);
        $height = imagesy($original);
        $scale = min(1.0, self::MAX_DIMENSION / max($width, $height));
        $smallest = null;

        while (true) {
            // Made smaller first, then turned upright: only the small copy is ever rotated.
            $resized = $this->upright(
                $this->resized($original, (int) max(1, round($width * $scale)), (int) max(1, round($height * $scale)), $mime),
                $orientation,
            );

            foreach ($mime === 'image/png' ? [9] : self::QUALITIES as $quality) {
                $encoded = $this->encode($resized, $mime, $quality);

                if ($smallest === null || strlen($encoded) < strlen($smallest)) {
                    $smallest = $encoded;
                }

                if (strlen($encoded) <= self::TARGET_BYTES) {
                    return $encoded;
                }
            }

            if (max($width, $height) * $scale * self::SHRINK_STEP < self::MIN_DIMENSION) {
                return $smallest;
            }

            $scale *= self::SHRINK_STEP;
        }
    }

    protected function resized(GdImage $image, int $width, int $height, string $mime): GdImage
    {
        if ($width === imagesx($image) && $height === imagesy($image)) {
            return $image;
        }

        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));

        if ($mime !== 'image/jpeg') {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        }

        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $canvas;
    }

    protected function encode(GdImage $image, string $mime, int $quality): string
    {
        ob_start();

        match ($mime) {
            'image/png' => (function () use ($image, $quality): void {
                imagesavealpha($image, true);
                imagepng($image, null, $quality);
            })(),
            'image/webp' => (function () use ($image, $quality): void {
                imagesavealpha($image, true);
                imagewebp($image, null, $quality);
            })(),
            default => imagejpeg($image, null, $quality),
        };

        return (string) ob_get_clean();
    }

    /**
     * A phone photo is often stored sideways with a note saying which way up
     * it goes. Re-encoding drops that note, so the turn is applied to the
     * pixels or the stored photo would come out on its side. The note is read
     * from the file itself.
     */
    protected function orientation(string $path): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($path);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    protected function upright(GdImage $image, int $orientation): GdImage
    {
        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $turned instanceof GdImage ? $turned : $image;
    }
}
