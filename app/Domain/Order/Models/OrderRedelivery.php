<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One more delivery attempt for an order whose delivery failed (D56).
 *
 * Append-only: the database refuses to update or delete a row. The order's
 * current attempt is one more than the number of these it has.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $attempt
 * @property OrderDeliveryStatus $delivery_status_before
 * @property string $currency_code
 * @property Money $charge_amount
 * @property ChargeResponsibility|null $responsibility
 * @property array<string, string>|null $responsibility_split
 * @property string $reason
 * @property int|null $actor_id
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read User|null $actor
 */
class OrderRedelivery extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'delivery_status_before' => OrderDeliveryStatus::class,
            'charge_amount' => MoneyCast::class,
            'responsibility' => ChargeResponsibility::class,
            'responsibility_split' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** The attempt the order is on now: 1 until it is first sent again. */
    public static function currentAttempt(Order $order): int
    {
        return max(1, (int) static::query()->where('order_id', $order->id)->max('attempt'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
