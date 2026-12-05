<?php

namespace App\Domain\Website\Models;

use App\Domain\Catalog\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product or a category a partner picked by hand for a home page section.
 *
 * @property int $id
 * @property int $website_home_section_id
 * @property int|null $website_product_id
 * @property int|null $category_id
 * @property int $position
 * @property-read WebsiteHomeSection $section
 * @property-read WebsiteProduct|null $websiteProduct
 * @property-read Category|null $category
 */
class WebsiteHomeSectionItem extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * @return BelongsTo<WebsiteHomeSection, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(WebsiteHomeSection::class, 'website_home_section_id');
    }

    /**
     * @return BelongsTo<WebsiteProduct, $this>
     */
    public function websiteProduct(): BelongsTo
    {
        return $this->belongsTo(WebsiteProduct::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
