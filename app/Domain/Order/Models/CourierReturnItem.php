<?php

namespace App\Domain\Order\Models;

use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a parcel coming back: how many units went out, and once it is
 * received, how many went back into stock and how many were damaged.
 *
 * @property int $id
 * @property string $public_id
 * @property int $courier_return_id
 * @property int $order_item_id
 * @property int $quantity_sent
 * @property int $restocked_quantity
 * @property int $damaged_quantity
 * @property-read CourierReturn $courierReturn
 * @property-read OrderItem $orderItem
 */
class CourierReturnItem extends Model
{
    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity_sent' => 'integer',
            'restocked_quantity' => 'integer',
            'damaged_quantity' => 'integer',
        ];
    }

    /** @return BelongsTo<CourierReturn, $this> */
    public function courierReturn(): BelongsTo
    {
        return $this->belongsTo(CourierReturn::class);
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
