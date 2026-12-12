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
     * small enough, not a type this compresses, unreadable, or the server has
     * no image library.
     */
    public function compress(string $bytes, string $mime): ?string
    {
        if (! $this->needsCompression(strlen($bytes), $mime)) {
            return null;
        }

        if (! $this->isAvailable()) {
            if (! self::$warnedUnavailable) {
                self::$warnedUnavailable = true;
                Log::warning('Image compression skipped: the GD extension is not installed on this server.');
            }

            return null;
        }

        $previousLimit = ini_get('memory_limit');
        ini_set('memory_limit', '1024M');

        try {
            $image = @imagecreatefromstring($bytes);

            if (! $image instanceof GdImage) {
                return null;
            }

            if ($mime === 'image/jpeg') {
                $image = $this->uprighted($image, $bytes);
            }

            return $this->encodeUnderTarget($image, $mime);
        } finally {
            if ($previousLimit !== false) {
                ini_set('memory_limit', $previousLimit);
            }
        }
    }

    /**
     * Shrink to the largest size and best quality that fits. Each size tries
     * every quality before the photo gets smaller; when nothing fits even at
     * the smallest size, the smallest result is returned — still far smaller
     * than what came in.
     */
    protected function encodeUnderTarget(GdImage $original, string $mime): string
    {
        $width = imagesx($original);
        $height = imagesy($original);
        $scale = min(1.0, self::MAX_DIMENSION / max($width, $height));
        $smallest = null;

        while (true) {
            $resized = $this->resized($original, (int) max(1, round($width * $scale)), (int) max(1, round($height * $scale)), $mime);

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

        $canvas = imagecreatetruecolor($width, $height);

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
     * pixels first or the stored photo would come out on its side.
     */
    protected function uprighted(GdImage $image, string $bytes): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $turned instanceof GdImage ? $turned : $image;
    }
}
