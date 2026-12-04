<?php

namespace App\Domain\Order\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A note staff left on an order (P6-7). Append-only.
 *
 * For the people running the platform only: never shown to the account that
 * placed the order, nor to its customer. A note that was wrong is answered by
 * another note — the table refuses an update or a delete from anywhere, and
 * Eloquent refuses one here first.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $author_id
 * @property string $body
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read User $author
 */
class OrderNote extends Model
{
    use HasPublicId;

    /** The longest note accepted, in characters. */
    public const MAX_LENGTH = 2000;

    public const UPDATED_AT = null;

    protected $guarded = [];

    public static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Order notes are append-only. Add another note instead.'));
        static::deleting(fn () => throw new LogicException('Order notes are append-only and cannot be deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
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
