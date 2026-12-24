<?php

namespace App\Domain\ContentLibrary\Jobs;

use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Support\ExternalImage;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Support\Media\ImageCompressor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;

/**
 * A small picture for an item that came without one (D92). The browser draws
 * them as files are chosen, pictures and videos alike; this is for the pictures
 * it could not, and for those of before D92. A list never loads an original.
 *
 * A picture's link gets one too (D123), drawn from the picture fetched once for
 * it: the small picture is kept, the picture itself never is.
 */
class MakeContentThumbnail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** Larger pictures are left without one rather than fill a worker's memory. */
    private const MOST_BYTES = 60 * 1024 * 1024;

    public function __construct(public readonly int $itemId) {}

    public function handle(ManagedStorage $storage, ImageCompressor $images, ExternalImage $links): void
    {
        $item = ContentItem::query()->with('file')->find($this->itemId);

        if ($item?->isImageLink() && $item->thumbnail_file_id === null) {
            $this->fromLink($item, $storage, $images, $links);

            return;
        }

        $file = $item?->file;

        if ($item === null || $file === null || $item->thumbnail_file_id !== null
            || ! in_array($file->mime_type, ImageCompressor::COMPRESSIBLE_TYPES, true)
            || $file->size_bytes > self::MOST_BYTES) {
            return;
        }

        $from = $storage->diskForFile($file)->readStream($file->path);

        if (! is_resource($from)) {
            return;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'banij-thumb-');

        try {
            file_put_contents($path, $from);
            $small = $images->thumbnail($path, $file->mime_type, ContentFiles::THUMBNAIL_SIDE);
        } finally {
            fclose($from);
            @unlink($path);
        }

        if ($small === null) {
            return;
        }

        $thumbnail = $this->keep($item, $small, $storage);

        // Only for the file it was drawn from: it may have been replaced meanwhile.
        ContentItem::query()->whereKey($item->id)->where('stored_file_id', $file->id)->whereNull('thumbnail_file_id')
            ->update(['thumbnail_file_id' => $thumbnail->id]);
    }

    /** One that does not open now is left with its icon, and tried again by `content-library thumbnails`. */
    protected function fromLink(ContentItem $item, ManagedStorage $storage, ImageCompressor $images, ExternalImage $links): void
    {
        $url = (string) $item->url;

        try {
            $copy = $links->copy($url);
        } catch (InvalidArgumentException) {
            return;
        }

        try {
            $small = $images->thumbnail($copy['path'], $copy['mime'], ContentFiles::THUMBNAIL_SIDE);
        } finally {
            @unlink($copy['path']);
        }

        if ($small === null) {
            return;
        }

        $thumbnail = $this->keep($item, $small, $storage);

        // Only for the address it was drawn from: it may have been changed meanwhile.
        ContentItem::query()->whereKey($item->id)->where('url', $url)->whereNull('thumbnail_file_id')
            ->update(['thumbnail_file_id' => $thumbnail->id]);
    }

    protected function keep(ContentItem $item, string $small, ManagedStorage $storage): StoredFile
    {
        $kept = ContentFiles::THUMBNAIL_PURPOSE.'/'.bin2hex(random_bytes(16)).'.webp';

        return StoredFile::query()->create([
            'purpose' => ContentFiles::THUMBNAIL_PURPOSE,
            'disk' => $storage->keep($small, $kept, 'public'),
            'path' => $kept,
            'visibility' => StorageVisibility::Public,
            'mime_type' => 'image/webp',
            'size_bytes' => strlen($small),
            'checksum' => hash('sha256', $small),
            'is_encrypted' => false,
            'created_by' => $item->created_by,
        ]);
    }
}
