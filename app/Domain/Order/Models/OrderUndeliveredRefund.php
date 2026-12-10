<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The refund of an online-paid order that was never delivered, opened when the
 * customer asked for their money back (D56).
 *
 * The refund request it opened is the truth about the money; this row follows
 * it. The order, the request, the amount and the reason can never change, and
 * the row is never deleted.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $refund_request_id
 * @property Money $amount
 * @property string $currency_code
 * @property string $reason
 * @property UndeliveredRefundStatus $status
 * @property int|null $actor_id
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Order $order
 * @property-read RefundRequest $refundRequest
 * @property-read User|null $actor
 */
class OrderUndeliveredRefund extends Model
{
    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'status' => UndeliveredRefundStatus::class,
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** The refund in progress or done for this order, if there is one. */
    public static function liveFor(Order $order): ?self
    {
        return static::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [UndeliveredRefundStatus::Requested->value, UndeliveredRefundStatus::Completed->value])
            ->first();
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<RefundRequest, $this> */
    public function refundRequest(): BelongsTo
    {
        return $this->belongsTo(RefundRequest::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
