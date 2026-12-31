<?php

namespace App\Domain\Order\Models;

use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\TrackCourierReturn;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dispatched order's parcel on its way back from the courier (return to
 * origin). Opened and cancelled by {@see TrackCourierReturn},
 * received by {@see ReceiveCourierReturn}.
 *
 * Moves no money: charges are the delivery outcome's (D55), refunds the
 * undelivered refund's (D56).
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int $order_id
 * @property int $business_account_id
 * @property int|null $website_id
 * @property string $reason
 * @property CourierReturnStatus $status
 * @property CarbonImmutable $opened_at
 * @property int|null $received_by
 * @property CarbonImmutable|null $received_at
 * @property string|null $received_note
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read Website|null $website
 * @property-read User|null $receiver
 * @property-read Collection<int, CourierReturnItem> $items
 */
class CourierReturn extends Model
{
    use HasPublicId;

    public const CANCELLED_SENT_AGAIN = 'sent_again';

    public const CANCELLED_DELIVERED = 'delivered';

    /** The order was cancelled with its goods here: its own cancellation put them back. */
    public const CANCELLED_WITH_ORDER = 'order_cancelled';

    protected $guarded = [];

    protected static function booted(): void
    {
        // A failed parcel received back can be what ends its order (D158).
        static::updated(function (CourierReturn $return): void {
            if ($return->wasChanged('status') && $return->status === CourierReturnStatus::Received) {
                Order::query()->find($return->order_id)?->refreshStage();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => CourierReturnStatus::class,
            'opened_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function isWaiting(): bool
    {
        return $this->status === CourierReturnStatus::WaitingForParcel;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<BusinessAccount, $this> */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /** @return BelongsTo<Website, $this> */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<CourierReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CourierReturnItem::class)->orderBy('id');
    }
}
