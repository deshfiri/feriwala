<?php

namespace App\Domain\Website\Models;

use App\Domain\Website\Home\HomeSections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One section of a storefront's home page as its partner set it up (D52). A
 * section with no row here shows as {@see HomeSections} defines it.
 *
 * @property int $id
 * @property int $website_id
 * @property string $key
 * @property string|null $title
 * @property bool $is_enabled
 * @property int $item_limit
 * @property int $position
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 * @property-read Collection<int, WebsiteHomeSectionItem> $items
 */
class WebsiteHomeSection extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'item_limit' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /**
     * What the partner picked by hand, in their order.
     *
     * @return HasMany<WebsiteHomeSectionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(WebsiteHomeSectionItem::class)->orderBy('position')->orderBy('id');
    }
}
