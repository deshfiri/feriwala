<?php

namespace App\Domain\ContentLibrary\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\Storage\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One file, one text or one link of a Product's content (D92). It is called by
 * its type and serial; the Product's name is read from the Product, so a renamed
 * Product is renamed here too.
 *
 * @property int $id
 * @property string $public_id
 * @property int $product_id
 * @property int $content_release_id
 * @property ContentType $type
 * @property int|null $serial
 * @property ContentStatus $status
 * @property int|null $stored_file_id
 * @property int|null $thumbnail_file_id
 * @property string|null $original_name
 * @property string|null $body
 * @property string|null $url
 * @property string|null $link_mime_type what a picture's link gave when it was checked (D123)
 * @property string|null $label
 * @property string|null $description
 * @property string|null $alt
 * @property int $sort_order
 * @property string|null $review_reason
 * @property int $downloads_count
 * @property int|null $created_by
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Product $product
 * @property-read ContentRelease $release
 * @property-read StoredFile|null $file
 * @property-read StoredFile|null $thumbnail
 */
class ContentItem extends Model
{
    use HasPublicId;
    use HasStateMachine;
    use SoftDeletes;

    /** A picture from before D92: nobody said whether it is a poster. */
    public const REVIEW_POSTER_OR_IMAGE = 'poster_or_image';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContentType::class,
            'status' => ContentStatus::class,
            'serial' => 'integer',
            'sort_order' => 'integer',
            'downloads_count' => 'integer',
            'published_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ContentRelease, $this>
     */
    public function release(): BelongsTo
    {
        return $this->belongsTo(ContentRelease::class, 'content_release_id');
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function thumbnail(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'thumbnail_file_id');
    }

    /**
     * What a Partner may read.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('content_items.status', ContentStatus::Published->value);
    }

    /**
     * Within one moment of publishing: the newer release first, then type by type
     * in the order of their numbers. A release of before D92 keeps the order it was
     * written in, where a text may explain the picture after it.
     *
     * @param  Builder<self>  $query
     */
    public static function inListOrder(Builder $query): void
    {
        $query->orderByDesc('content_release_id')
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM content_releases r WHERE r.id = content_items.content_release_id AND r.legacy_id IS NOT NULL) THEN sort_order END')
            ->orderByRaw('array_position(?::text[], type::text)', ['{'.implode(',', array_column(ContentType::cases(), 'value')).'}'])
            ->orderByRaw('serial asc nulls last')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** Whether there is something to save: a link is only opened, unless it is a picture's (D123). */
    public function isDownloadable(): bool
    {
        return $this->url === null || $this->isImageLink();
    }

    /** A picture released by its address on another website (D123). */
    public function isImageLink(): bool
    {
        return $this->url !== null && $this->link_mime_type !== null;
    }

    /** "Product Video 05"; without a number until it is published. */
    public function name(): string
    {
        return $this->serial === null
            ? $this->type->label()
            : $this->type->label().' '.self::number($this->serial);
    }

    /** 1 is 01, and 100 is 100. */
    public static function number(int $serial): string
    {
        return str_pad((string) $serial, 2, '0', STR_PAD_LEFT);
    }

    /** What it is to look at: decides the icon, the preview and the actions. */
    public function kind(): string
    {
        $mime = (string) $this->file?->mime_type;

        return match (true) {
            $this->isImageLink() => 'image',
            $this->url !== null => 'link',
            $this->body !== null => 'text',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'image/') => 'image',
            default => 'document',
        };
    }
}
