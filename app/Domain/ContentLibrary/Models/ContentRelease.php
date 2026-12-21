<?php

namespace App\Domain\ContentLibrary\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * One press of Publish: the items that went out for one Product together (D92).
 * It has no title of its own; `legacy_title` is what staff typed before D92.
 *
 * @property int $id
 * @property string $public_id
 * @property int $product_id
 * @property string $source
 * @property int|null $legacy_id
 * @property string|null $legacy_title
 * @property ContentStatus $status
 * @property string|null $notes
 * @property string|null $internal_notes
 * @property bool $notify_partners
 * @property string|null $request_key
 * @property string|null $batch
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $notified_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Product $product
 * @property-read User|null $creator
 * @property-read Collection<int, ContentItem> $items
 */
class ContentRelease extends Model
{
    use HasPublicId;
    use HasStateMachine;
    use SoftDeletes;

    /** Put together in the upload form. */
    public const SOURCE_UPLOAD = 'upload';

    /** Copied from a Content Library item of before D92. */
    public const SOURCE_LIBRARY = 'library';

    /** An update published on the Product's own page. */
    public const SOURCE_PRODUCT_UPDATE = 'product_update';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'notify_partners' => 'boolean',
            'scheduled_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * In the order staff put them.
     *
     * @return HasMany<ContentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ContentItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Each release's own number, counted for its Product in the order they went
     * out: Release 01, 02, 03. One that is unpublished keeps its place; one that is
     * deleted is not counted, and those after it move up.
     *
     * @return array<int, int> by release id; none for what has not been out
     */
    public static function numbersFor(int $productId): array
    {
        return DB::table('content_releases')
            ->where('product_id', $productId)
            ->whereNotNull('published_at')
            ->whereNull('deleted_at')
            ->selectRaw('id, row_number() over (order by published_at, id) as number')
            ->pluck('number', 'id')
            ->map(fn ($number) => (int) $number)
            ->all();
    }

    /**
     * What is out now.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('content_releases.status', ContentStatus::Published->value);
    }
}
