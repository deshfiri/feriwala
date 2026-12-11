<?php

namespace App\Domain\Order\Models;

use App\Concerns\HasPublicId;
use App\Domain\Order\Enums\ContactChannel;
use App\Domain\Order\Enums\ContactOutcome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One call or message staff had with an order's customer (D59). Append-only.
 *
 * For the people running the platform only, like staff notes: never shown to
 * the account that placed the order nor to its customer. A wrong entry is
 * answered by another — the table refuses an update or a delete, and Eloquent
 * refuses one here first.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $author_id
 * @property ContactChannel $channel
 * @property string $direction outbound (staff reached out) or inbound (the customer did)
 * @property ContactOutcome $outcome
 * @property string|null $summary what was said
 * @property string|null $next_step what happens next
 * @property CarbonImmutable|null $follow_up_at when to try again or check back
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read User $author
 */
class OrderCustomerContact extends Model
{
    use HasPublicId;

    public const SUMMARY_MAX = 2000;

    public const NEXT_STEP_MAX = 500;

    public const DIRECTIONS = ['outbound', 'inbound'];

    public const UPDATED_AT = null;

    protected $guarded = [];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Customer contact entries are append-only. Log another instead.'));
        static::deleting(fn () => throw new LogicException('Customer contact entries are append-only and cannot be deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => ContactChannel::class,
            'outcome' => ContactOutcome::class,
            'follow_up_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
