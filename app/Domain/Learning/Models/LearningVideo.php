<?php

namespace App\Domain\Learning\Models;

use App\Concerns\HasPublicId;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A learning video (decided 2026-12-14). Partners see it only while it is
 * published, its publication time has come and its category is on.
 *
 * @property int $id
 * @property string $public_id
 * @property int $learning_category_id
 * @property string $title
 * @property string|null $description
 * @property LearningVideoSource $source
 * @property string|null $url
 * @property string|null $provider_id
 * @property int|null $video_file_id
 * @property string|null $thumbnail_url
 * @property int|null $thumbnail_file_id
 * @property int|null $duration_seconds
 * @property list<string> $keywords
 * @property int $priority
 * @property CarbonImmutable|null $published_at
 * @property bool $is_featured
 * @property bool $show_on_dashboard
 * @property bool $notify_partners
 * @property CarbonImmutable|null $notified_at
 * @property LearningVideoStatus $status
 * @property int $views_count
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read LearningCategory $category
 * @property-read StoredFile|null $videoFile
 * @property-read StoredFile|null $thumbnailFile
 */
class LearningVideo extends Model
{
    use HasPublicId;
    use SoftDeletes;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LearningVideoSource::class,
            'status' => LearningVideoStatus::class,
            'keywords' => 'array',
            'priority' => 'integer',
            'duration_seconds' => 'integer',
            'views_count' => 'integer',
            'is_featured' => 'boolean',
            'show_on_dashboard' => 'boolean',
            'notify_partners' => 'boolean',
            'published_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<LearningCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(LearningCategory::class, 'learning_category_id');
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function videoFile(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'video_file_id');
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function thumbnailFile(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'thumbnail_file_id');
    }

    /**
     * @return HasMany<LearningVideoProgress, $this>
     */
    public function progress(): HasMany
    {
        return $this->hasMany(LearningVideoProgress::class);
    }

    /**
     * @return HasMany<LearningVideoView, $this>
     */
    public function views(): HasMany
    {
        return $this->hasMany(LearningVideoView::class);
    }

    /**
     * What a Partner may watch: published, its time come, in a category that is on.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return self::constrainVisible($query);
    }

    /**
     * The same, for a query handed in from elsewhere (a relation count, say).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function constrainVisible(Builder $query): Builder
    {
        return $query
            ->where('status', LearningVideoStatus::Published->value)
            ->where('published_at', '<=', now())
            ->whereHas('category', fn (Builder $category) => $category->where('is_enabled', true));
    }

    public function isVisible(): bool
    {
        return $this->status === LearningVideoStatus::Published
            && $this->published_at !== null
            && ! $this->published_at->isFuture()
            && $this->category->is_enabled;
    }

    /** The thumbnail: an image staff uploaded, else the provider's own, else none. */
    public function thumbnail(): ?string
    {
        if ($this->thumbnailFile !== null) {
            return app(ManagedStorage::class)->url($this->thumbnailFile);
        }

        return $this->thumbnail_url;
    }

    /** Where an uploaded file or a direct link plays from; null for a provider's player. */
    public function playbackUrl(): ?string
    {
        return match ($this->source) {
            LearningVideoSource::Upload => $this->videoFile === null ? null : app(ManagedStorage::class)->url($this->videoFile),
            LearningVideoSource::Url => $this->url,
            default => null,
        };
    }
}
