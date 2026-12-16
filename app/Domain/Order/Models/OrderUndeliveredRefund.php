<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * The refund in progress or done for this order, if there is one. One the gateway
     * turned down is still approved and can still be given back, so it counts until
     * staff reject it (D75).
     */
    public static function liveFor(Order $order): ?self
    {
        return static::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [UndeliveredRefundStatus::Requested->value, UndeliveredRefundStatus::Completed->value, UndeliveredRefundStatus::Failed->value])
            ->first();
    }

    /** The undelivered refund a request belongs to, if it does. */
    public static function forRequest(RefundRequest $refund): ?self
    {
        return static::query()
            ->where('refund_request_id', $refund->id)
            ->orWhereHas('requests', fn (Builder $query) => $query->whereKey($refund->id))
            ->first();
    }

    /**
     * The undelivered order each refund request is for, by request id.
     *
     * @param  Collection<int, int>  $requests
     * @return Collection<int, int>
     */
    public static function ordersFor(Collection $requests): Collection
    {
        return static::query()->whereIn('refund_request_id', $requests)->pluck('order_id', 'refund_request_id')
            ->union(DB::table('order_undelivered_refund_requests AS link')
                ->join('order_undelivered_refunds AS refund', 'refund.id', '=', 'link.order_undelivered_refund_id')
                ->whereIn('link.refund_request_id', $requests)
                ->pluck('refund.order_id', 'link.refund_request_id'));
    }

    /**
     * Every request opened for it: one for each payment the order was paid with (D71).
     *
     * @return BelongsToMany<RefundRequest, $this>
     */
    public function requests(): BelongsToMany
    {
        return $this->belongsToMany(RefundRequest::class, 'order_undelivered_refund_requests');
    }

    /**
     * Those, or the one it names when it is older than the list.
     *
     * @return Collection<int, RefundRequest>
     */
    public function allRequests(): Collection
    {
        $requests = $this->requests()->get()->toBase();

        return $requests->isNotEmpty() ? $requests : collect([$this->refundRequest]);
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
