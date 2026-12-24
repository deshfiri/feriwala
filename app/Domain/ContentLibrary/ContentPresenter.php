<?php

namespace App\Domain\ContentLibrary;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductDescription;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentCounts;
use App\Domain\ContentLibrary\Support\ContentFileNames;
use App\Domain\Storage\ManagedStorage;
use Illuminate\Support\Str;

/**
 * Content as the pages and the app are given it.
 *
 * Everything is data, never markup: text is shown as text, and only http(s)
 * links are ever stored. A list row carries a small picture and no address of
 * a file; that is only in {@see preview()}, for the one item opened.
 *
 * A picture's link is a picture to everybody who reads it (D123): no address in
 * its row, so it is downloaded as a picture is, and `by_link` for staff, who
 * change its address instead of replacing a file.
 */
class ContentPresenter
{
    public function __construct(
        protected ManagedStorage $storage,
        protected ProductMediaStore $media,
    ) {}

    /**
     * One row of a list. Wants `file`, `thumbnail` and `release` loaded.
     *
     * @return array<string, mixed>
     */
    public function row(ContentItem $item, bool $isNew = false): array
    {
        return [
            'id' => $item->public_id,
            'release' => $item->release->public_id,
            'name' => $item->name(),
            'type' => $item->type->value,
            'group' => $item->type->group()->value,
            'kind' => $item->kind(),
            // What staff called it, or the title it had before D92.
            'label' => $item->label ?? $item->release->legacy_title,
            'excerpt' => $item->body === null ? null : Str::limit(Str::squish($item->body), 140),
            'format' => $item->file === null && ! $item->isImageLink() ? null : strtoupper(ContentFileNames::extension($item)),
            'size' => $item->file?->size_bytes,
            'thumbnail' => $item->thumbnail === null ? null : $this->storage->url($item->thumbnail),
            'link' => $item->isImageLink() ? null : $item->url,
            'by_link' => $item->url !== null,
            'published_at' => $item->published_at?->toIso8601String(),
            'is_new' => $isNew,
        ];
    }

    /**
     * One item opened: its address or its words, and the name it is saved under.
     *
     * @return array<string, mixed>
     */
    public function preview(ContentItem $item, Product $product): array
    {
        return [
            ...$this->row($item),
            'product' => $product->name,
            'mime' => $item->file->mime_type ?? $item->link_mime_type,
            'url' => $item->file === null ? $item->url : $this->storage->url($item->file),
            'embed_url' => $item->url === null || $item->isImageLink() ? null : ContentFiles::embedUrl($item->url),
            'text' => $item->body,
            // The optional title of the item itself, not that of an earlier release.
            'title' => $item->label,
            // As it was laid out, and the words alone: a social network takes no more.
            'description' => ProductDescription::html($item->description),
            'description_text' => ProductDescription::text($item->description),
            'alt' => $item->alt,
            'filename' => $item->isDownloadable() ? ContentFileNames::of($item, $product) : null,
        ];
    }

    /**
     * What a release is called: the title it was given before D92, else what is
     * in it ("3 videos and 5 posters").
     *
     * @param  array<string, int>  $counts  by content group
     */
    public static function releaseTitle(?string $legacyTitle, array $counts): string
    {
        return $legacyTitle ?? Str::ucfirst(ContentCounts::phrase($counts));
    }

    /**
     * A release's items in the block shape the mobile app reads. Wants
     * `items.file` loaded, and only the items that are out.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(ContentRelease $release): array
    {
        $blocks = [];

        foreach ($release->items as $item) {
            $url = $item->file === null ? $item->url : $this->storage->url($item->file);
            $embed = $item->url === null || $item->isImageLink() ? null : ContentFiles::embedUrl($item->url);
            $about = ProductDescription::text($item->description);

            $block = match (true) {
                $item->body !== null => ['type' => 'text', 'text' => $item->body],
                $url === null => null,
                $item->kind() === 'image' => ['type' => 'image', 'url' => $url, 'mime_type' => $item->file->mime_type ?? $item->link_mime_type, 'alt' => $item->alt ?? $item->label, 'caption' => $about ?? $item->label],
                $item->kind() === 'video' => ['type' => 'video', 'url' => $url, 'mime_type' => $item->file?->mime_type, 'alt' => $item->alt ?? $item->label, 'caption' => $about ?? $item->label],
                $embed !== null => ['type' => 'video', 'url' => $url, 'embed_url' => $embed, 'mime_type' => null, 'caption' => $item->label ?? $about],
                default => ['type' => 'link', 'url' => $url, 'label' => $item->label ?? ($item->file === null ? $url : $item->name()), 'description' => $about],
            };

            if ($block !== null) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /** The Product's first picture, for its row. Wants `media` loaded. */
    public function picture(Product $product): ?string
    {
        $image = $product->media->first();

        return $image === null ? null : $this->media->url($image->path, $image->disk);
    }
}
