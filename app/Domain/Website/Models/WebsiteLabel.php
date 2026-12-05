<?php

namespace App\Domain\Website\Models;

use App\Concerns\HasPublicId;
use App\Domain\Website\Home\ProductLabels;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A label a partner puts on products in their storefront (D52): one of the
 * built-in ones ({@see ProductLabels}), which carries
 * a `key`, or one of their own. Each website has its own, with its own name
 * and colours.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property string|null $key
 * @property string $name
 * @property string $background
 * @property string $color
 * @property int $position
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 */
class WebsiteLabel extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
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
     * @return BelongsToMany<WebsiteProduct, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(WebsiteProduct::class, 'website_product_label');
    }

    public function isBuiltIn(): bool
    {
        return $this->key !== null;
    }

    /**
     * As the storefront receives it.
     *
     * @return array{key: string|null, name: string, background: string, color: string}
     */
    public function payload(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'background' => $this->background, 'color' => $this->color];
    }
}
