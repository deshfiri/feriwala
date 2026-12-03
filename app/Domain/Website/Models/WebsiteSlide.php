<?php

namespace App\Domain\Website\Models;

use App\Concerns\HasPublicId;
use App\Domain\Website\BannerLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One picture of a storefront's home page slider.
 *
 * The shop's own marketing, public by intent: it is shown to every visitor.
 * The caption is the picture's alt text, the link (vetted like the banner's,
 * {@see BannerLink}) where a tap on it goes.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property string $image_path
 * @property string|null $title
 * @property string|null $link_url
 * @property int $position
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 */
class WebsiteSlide extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'position' => 'integer',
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
     * In the order the shop arranged them.
     *
     * @param  Builder<WebsiteSlide>  $query
     * @return Builder<WebsiteSlide>
     */
    public function scopeArranged(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }
}
