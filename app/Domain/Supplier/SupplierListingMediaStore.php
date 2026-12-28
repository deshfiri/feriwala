<?php

namespace App\Domain\Supplier;

use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\UploadLimit;
use App\Domain\Supplier\Actions\ManageSupplierListingMedia;
use App\Domain\Supplier\Models\SupplierListingMedia;
use App\Domain\Supplier\Models\SupplierProductListing;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use League\Flysystem\UnableToRetrieveMetadata;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Supplier listing images, on the private `supplier-media` disk (Supplier
 * Bulk Product Listing batch) -- the same validation shape as
 * {@see ProductMediaStore}, since the batch's spec asks
 * for "secure storage using existing media conventions," but never on the
 * `public` disk: a listing is a pre-approval proposal, not a published
 * storefront asset, and it may carry Supplier-identifying context (D25).
 *
 * Who may **put** a file here is enforced by the calling action
 * ({@see ManageSupplierListingMedia}), not by
 * this class -- exactly the division `ProductMediaStore` already draws.
 *
 * Kept through {@see ManagedStorage::keep()}: switches to
 * Cloudflare R2 the moment that is configured, exactly like every other
 * surface, but keeps landing on its own dedicated `supplier-media` disk
 * (never the generic shared `private` one) while R2 is off, so existing
 * rows and on-disk layout are untouched.
 */
class SupplierListingMediaStore
{
    public const DISK = 'supplier-media';

    /** @var array<int, string> */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * 5 MB: a large product photograph, not a camera RAW -- the same limit
     * {@see ProductMediaStore::IMAGE_MAX_BYTES} uses.
     */
    public const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    /** @var array<string, string> */
    protected const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        protected ManagedStorage $storage,
    ) {}

    /**
     * The largest picture that is taken: one the browser put in R2 itself is held
     * to Banij's own limit only ({@see UploadLimit}).
     */
    public static function maxBytes(?UploadedFile $file = null): int
    {
        return UploadLimit::for(self::IMAGE_MAX_BYTES, $file);
    }

    /**
     * Store an upload against a listing.
     *
     * @return array{path: string, disk: string, mime_type: string, size_bytes: int, width: int|null, height: int|null}
     */
    public function store(UploadedFile $file, SupplierProductListing $listing): array
    {
        $mime = (string) $file->getMimeType();
        $size = (int) $file->getSize();

        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw new InvalidArgumentException("Images of type [{$mime}] are not accepted.");
        }

        if ($size > self::maxBytes()) {
            throw new InvalidArgumentException(sprintf(
                'This image is too large. The limit is %d MB.',
                (int) (self::maxBytes() / (1024 * 1024)),
            ));
        }

        $dimensions = @getimagesize($file->getRealPath());
        [$width, $height] = is_array($dimensions) ? [(int) $dimensions[0], (int) $dimensions[1]] : [null, null];

        $path = sprintf(
            'supplier-listings/%s/%s.%s',
            $listing->public_id,
            bin2hex(random_bytes(16)),
            self::EXTENSIONS[$mime],
        );

        $disk = $this->storage->keep($file, $path, self::DISK);

        return [
            'path' => $path,
            'disk' => $disk,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Send a picture from the disk its row records. Who may see it is the
     * caller's to check, before asking.
     *
     * A picture whose file is gone is "not found". The disk fails in the same way
     * when it cannot be reached, and that stays an error: the picture may be there.
     *
     * @param  array<string, string>  $headers
     */
    public function respond(SupplierListingMedia $media, array $headers = []): StreamedResponse
    {
        $disk = $this->storage->resolveNamedDisk($media->disk);

        try {
            return $disk->response($media->path, null, ['Content-Type' => $media->mime_type, ...$headers]);
        } catch (UnableToRetrieveMetadata $exception) {
            // Asked only now, so a picture that is there costs no extra question.
            if ($disk->exists($media->path)) {
                throw $exception;
            }

            Log::warning('A vendor listing picture has no file.', ['media' => $media->public_id, 'disk' => $media->disk]);

            abort(404);
        }
    }

    /**
     * `$disk` should be the row's own stored disk when the caller has it.
     */
    public function delete(?string $path, ?string $disk = null): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->storage->resolveNamedDisk($disk ?? self::DISK)->delete($path);
    }
}
