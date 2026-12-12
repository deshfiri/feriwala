<?php

use App\Support\Media\ImageCompressor;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;

/*
 * D66: every photo uploaded anywhere in Banij is under 2 MB before it is
 * stored, keeping its own format, and a photo already small enough is left
 * byte for byte as it came.
 */

/**
 * A photo of pure noise: it barely compresses, so at this size it is well over
 * 2 MB, the way a real phone photo is.
 */
function imageCompressionNoisePhoto(string $mime, int $width = 3000, int $height = 2400, bool $transparent = false): string
{
    $tile = imagecreatetruecolor(256, 256);

    if ($transparent) {
        imagealphablending($tile, false);
        imagesavealpha($tile, true);
    }

    for ($x = 0; $x < 256; $x++) {
        for ($y = 0; $y < 256; $y++) {
            $colour = $transparent
                ? imagecolorallocatealpha($tile, random_int(0, 255), random_int(0, 255), random_int(0, 255), random_int(0, 100))
                : imagecolorallocate($tile, random_int(0, 255), random_int(0, 255), random_int(0, 255));
            imagesetpixel($tile, $x, $y, (int) $colour);
        }
    }

    $image = imagecreatetruecolor($width, $height);

    if ($transparent) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }

    for ($x = 0; $x < $width; $x += 256) {
        for ($y = 0; $y < $height; $y += 256) {
            // A shifted tile each time, so the photo has no repeat to exploit.
            imagecopy($image, $tile, $x, $y, random_int(0, 64), random_int(0, 64), 256, 256);
        }
    }

    ob_start();

    match ($mime) {
        'image/png' => imagepng($image, null, 0),
        'image/webp' => imagewebp($image, null, 100),
        default => imagejpeg($image, null, 100),
    };

    return (string) ob_get_clean();
}

function imageCompressionUpload(string $bytes, string $name): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'banij-test-');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
}

describe('the compressor', function () {
    it('brings a large JPEG under 2 MB, still a JPEG, at no more than 2560 pixels on its longest side', function () {
        $original = imageCompressionNoisePhoto('image/jpeg', 4000, 3000);
        expect(strlen($original))->toBeGreaterThan(ImageCompressor::TARGET_BYTES);

        $compressed = app(ImageCompressor::class)->compress($original, 'image/jpeg');

        $size = getimagesizefromstring((string) $compressed);

        expect(strlen((string) $compressed))->toBeLessThanOrEqual(ImageCompressor::TARGET_BYTES)
            ->and($size['mime'])->toBe('image/jpeg')
            ->and(max($size[0], $size[1]))->toBeLessThanOrEqual(ImageCompressor::MAX_DIMENSION)
            // The shape is kept: 4:3 in, 4:3 out.
            ->and(round($size[0] / $size[1], 2))->toBe(1.33);
    });

    it('keeps a PNG a PNG, transparency and all', function () {
        $original = imageCompressionNoisePhoto('image/png', 1800, 1400, transparent: true);
        expect(strlen($original))->toBeGreaterThan(ImageCompressor::TARGET_BYTES);

        $compressed = (string) app(ImageCompressor::class)->compress($original, 'image/png');
        $image = imagecreatefromstring($compressed);
        $seeThrough = collect(range(0, 99))
            ->filter(fn (int $i) => ((imagecolorat($image, $i * 7, $i * 5) >> 24) & 0x7F) > 0)
            ->count();

        expect(strlen($compressed))->toBeLessThanOrEqual(ImageCompressor::TARGET_BYTES)
            ->and(getimagesizefromstring($compressed)['mime'])->toBe('image/png')
            ->and($seeThrough)->toBeGreaterThan(50);
    });

    it('keeps a WebP a WebP', function () {
        $original = imageCompressionNoisePhoto('image/webp', 4000, 3000);
        expect(strlen($original))->toBeGreaterThan(ImageCompressor::TARGET_BYTES);

        $compressed = (string) app(ImageCompressor::class)->compress($original, 'image/webp');

        expect(strlen($compressed))->toBeLessThanOrEqual(ImageCompressor::TARGET_BYTES)
            ->and(getimagesizefromstring($compressed)['mime'])->toBe('image/webp');
    });

    it('leaves a photo already under 2 MB, and anything that is not a photo, exactly as it is', function () {
        $small = imageCompressionNoisePhoto('image/jpeg', 400, 300);
        $compressor = app(ImageCompressor::class);

        expect($compressor->compress($small, 'image/jpeg'))->toBeNull()
            ->and($compressor->compress(str_repeat('%PDF-1.7 ', 400_000), 'application/pdf'))->toBeNull();
    });

    it('gives back nothing, rather than failing, for bytes that only claim to be a photo', function () {
        expect(app(ImageCompressor::class)->compress(str_repeat('x', ImageCompressor::TARGET_BYTES + 10), 'image/jpeg'))->toBeNull();
    });
});

describe('every upload', function () {
    beforeEach(function () {
        Route::post('/__test/uploads', function (Request $request) {
            $describe = fn (UploadedFile $file) => [
                'size' => $file->getSize(),
                'mime' => $file->getMimeType(),
                'name' => $file->getClientOriginalName(),
            ];

            return [
                'photo' => $describe($request->file('photo')),
                'nested' => array_map($describe, $request->file('gallery')),
                'pdf' => $describe($request->file('document')),
            ];
        });
    });

    it('arrives at the controller under 2 MB, nested ones too, with its name kept and a PDF untouched', function () {
        $pdf = UploadedFile::fake()->create('scan.pdf', 3000, 'application/pdf');

        $response = $this->post('/__test/uploads', [
            'photo' => imageCompressionUpload(imageCompressionNoisePhoto('image/jpeg'), 'camera.jpg'),
            'gallery' => [
                imageCompressionUpload(imageCompressionNoisePhoto('image/jpeg', 400, 300), 'small.jpg'),
                imageCompressionUpload(imageCompressionNoisePhoto('image/jpeg'), 'big.jpg'),
            ],
            'document' => $pdf,
        ])->assertOk();

        expect($response->json('photo.size'))->toBeLessThanOrEqual(ImageCompressor::TARGET_BYTES)
            ->and($response->json('photo.mime'))->toBe('image/jpeg')
            ->and($response->json('photo.name'))->toBe('camera.jpg')
            ->and($response->json('nested.1.size'))->toBeLessThanOrEqual(ImageCompressor::TARGET_BYTES)
            ->and($response->json('nested.0.name'))->toBe('small.jpg')
            ->and($response->json('pdf.size'))->toBe(3000 * 1024);
    });

    it('keeps a live KYC selfie exactly as the camera took it', function () {
        Route::post('/__test/selfie', fn (Request $request) => ['size' => $request->file('file')->getSize()]);
        $selfie = imageCompressionNoisePhoto('image/jpeg');

        $this->post('/__test/selfie', [
            'file' => imageCompressionUpload($selfie, 'selfie.jpg'),
            'captured_live' => '1',
        ])->assertOk()->assertJsonPath('size', strlen($selfie));
    });
});
