<?php

namespace App\Domain\Learning\Models;

use App\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Learning Center category (decided 2026-12-14): named in English and
 * Bangla, ordered by staff, and turned off without deleting it — a category
 * that is off hides its videos from Partners.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $name_bn
 * @property string $slug
 * @property int $sort_order
 * @property bool $is_enabled
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class LearningCategory extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<LearningVideo, $this>
     */
    public function videos(): HasMany
    {
        return $this->hasMany(LearningVideo::class);
    }

    /** The name in the reader's language, English when there is no Bangla. */
    public function localName(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'bn' && is_string($this->name_bn) && $this->name_bn !== ''
            ? $this->name_bn
            : $this->name;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
