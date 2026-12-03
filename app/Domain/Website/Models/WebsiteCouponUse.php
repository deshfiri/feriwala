<?php

namespace App\Domain\Website\Models;

use App\Domain\Order\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One order a website coupon was used on (D44).
 *
 * @property int $id
 * @property int $website_coupon_id
 * @property int $order_id
 * @property int $website_customer_id
 * @property CarbonImmutable|null $created_at
 * @property-read WebsiteCoupon $coupon
 * @property-read Order $order
 * @property-read WebsiteCustomer $customer
 */
class WebsiteCouponUse extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<WebsiteCoupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(WebsiteCoupon::class, 'website_coupon_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<WebsiteCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(WebsiteCustomer::class, 'website_customer_id');
    }
}
