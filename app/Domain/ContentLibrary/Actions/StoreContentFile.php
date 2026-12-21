<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;

/**
 * Keeps a file chosen in the upload form, as it was sent and at its own quality
 * (D92). It belongs to nothing until a release names it, and is swept away when
 * none does.
 */
class StoreContentFile
{
    public function __construct(protected StoreManagedFile $store) {}

    /**
     * @throws AuthorizationException
     * @throws UnacceptableFile
     */
    public function handle(User $actor, UploadedFile $file): StoredFile
    {
        self::authorize($actor);

        return $this->store->handle(
            file: $file,
            purpose: ContentFiles::PURPOSE,
            visibility: StorageVisibility::Public,
            allowedMimeTypes: ContentFiles::types(),
            maxBytes: ContentFiles::maxBytes(),
            createdBy: $actor->id,
            extensionsByMime: ContentFiles::EXTENSIONS,
        );
    }

    /**
     * The small picture the browser drew of it.
     *
     * @throws UnacceptableFile
     */
    public function thumbnail(User $actor, UploadedFile $file): StoredFile
    {
        self::authorize($actor);

        return $this->store->handle(
            file: $file,
            purpose: ContentFiles::THUMBNAIL_PURPOSE,
            visibility: StorageVisibility::Public,
            allowedMimeTypes: ['image/jpeg', 'image/webp', 'image/png'],
            maxBytes: ContentFiles::THUMBNAIL_MAX_BYTES,
            createdBy: $actor->id,
        );
    }

    /**
     * The item of this Product that already holds the same file, if there is one:
     * by its bytes, or by its name and length where the bytes were never read
     * here as a whole (a file sent in parts).
     */
    public function sameIn(Product $product, StoredFile $file, string $name): ?ContentItem
    {
        return ContentItem::query()
            ->where('product_id', $product->id)
            ->where('stored_file_id', '!=', $file->id)
            ->whereHas('file', fn ($files) => $files
                ->where('size_bytes', $file->size_bytes)
                ->when($file->checksum !== null, fn ($inner) => $inner->where(fn ($same) => $same
                    ->where('checksum', $file->checksum)
                    ->orWhereNull('checksum'))))
            ->when($file->checksum === null, fn ($items) => $items->where('original_name', $name))
            ->with('file')
            ->get()
            ->first(fn (ContentItem $item) => ($item->file?->checksum !== null && $item->file->checksum === $file->checksum) || $item->original_name === $name);
    }

    /** @throws AuthorizationException */
    public static function authorize(User $actor): void
    {
        ContentLibraryPolicy::authorize(
            ContentLibraryPolicy::canPublish($actor) || ContentLibraryPolicy::canEdit($actor),
            'You may not upload library content.',
        );
    }
}
