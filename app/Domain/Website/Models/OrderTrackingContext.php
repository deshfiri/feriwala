<?php

namespace App\Domain\Website\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the storefront knew about the visitor when an order was placed:
 * consent, click ids (gclid, gbraid, wbraid, fbclid, ttclid), UTM parameters,
 * the analytics client and session ids, the browser's fbp/fbc/ttp cookies, the
 * page, IP address and user agent.
 *
 * Kept by the storefront's order reference, so it is in place before the order
 * exists; the order's own id is filled in once it does. Used only to attribute
 * the order's server-side conversions to the visit that produced them.
 *
 * @property int $id
 * @property int $website_id
 * @property string $storefront_order_reference
 * @property int|null $order_id
 * @property array<string, mixed> $context
 */
class OrderTrackingContext extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['context' => 'array'];
    }
}
