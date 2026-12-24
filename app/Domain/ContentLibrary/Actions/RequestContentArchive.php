<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Jobs\BuildContentArchive;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Support\ContentFileNames;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * A ZIP of some of a Product's content (D92): the one already made for these
 * very files, or a new one put together in the background.
 *
 * What it is made of is written into its fingerprint: the items, the files they
 * hold and the Product's name. Anything of that changing makes it another ZIP, so
 * an old one is never handed out as the new.
 */
class RequestContentArchive
{
    /**
     * @param  Collection<int, ContentItem>  $items  already narrowed to what the person may read
     *
     * @throws InvalidArgumentException
     */
    public function handle(User $user, Product $product, Collection $items, ?ContentGroup $group = null): ContentArchive
    {
        $items = $items->filter(fn (ContentItem $item) => $item->isDownloadable())->values();

        if ($items->isEmpty()) {
            throw new InvalidArgumentException((string) __('content_library.errors.nothing_to_download'));
        }

        $bytes = (int) $items->sum(fn (ContentItem $item) => $item->file->size_bytes ?? strlen((string) $item->body));

        if ($bytes > (int) config('content_library.archives.max_megabytes') * 1024 * 1024) {
            throw new InvalidArgumentException((string) __('content_library.errors.archive_too_large', [
                'size' => (int) floor((int) config('content_library.archives.max_megabytes') / 1024),
            ]));
        }

        $name = ContentFileNames::archive($product, $group);
        $fingerprint = hash('sha256', (string) json_encode([
            $name,
            // A picture's link by its address too, and only then: every other ZIP keeps its fingerprint.
            $items->sortBy('id')->map(fn (ContentItem $item) => [$item->id, $item->type->value, $item->serial, $item->stored_file_id, $item->body === null ? null : md5($item->body), ...($item->isImageLink() ? [$item->url] : [])])->values()->all(),
        ]));

        $ready = $this->live($fingerprint);

        if ($ready !== null) {
            return $ready;
        }

        try {
            $archive = ContentArchive::create([
                'product_id' => $product->id,
                'fingerprint' => $fingerprint,
                'name' => $name,
                'item_ids' => $items->pluck('id')->all(),
                'skipped' => [],
                'status' => ContentArchive::PENDING,
                'files_total' => $items->count(),
                'bytes_total' => $bytes,
                'requested_by' => $user->id,
                'expires_at' => now()->addHours((int) config('content_library.archives.keep_hours')),
            ]);
        } catch (UniqueConstraintViolationException $twice) {
            // Somebody asked for the same files at the same moment.
            return $this->live($fingerprint) ?? throw $twice;
        }

        BuildContentArchive::dispatch($archive->id);

        return $archive->refresh();
    }

    protected function live(string $fingerprint): ?ContentArchive
    {
        $archive = ContentArchive::query()
            ->where('fingerprint', $fingerprint)
            ->whereIn('status', [ContentArchive::PENDING, ContentArchive::PREPARING, ContentArchive::READY])
            ->first();

        // Past its time and not swept yet: out of the way for a new one. So is one
        // nobody has worked on for a quarter of an hour, whose worker was stopped.
        if ($archive !== null && ($archive->expires_at->isPast()
            || ($archive->status !== ContentArchive::READY && $archive->updated_at?->lt(now()->subMinutes(15))))) {
            $archive->forceFill(['status' => ContentArchive::FAILED, 'failure' => 'stopped'])->save();

            return null;
        }

        return $archive;
    }
}
