<?php

namespace App\Domain\Order\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One printing of an order's invoice or shipping label. Append-only: a reprint
 * is another row.
 *
 * @property int $id
 * @property int $order_id
 * @property string $kind
 * @property string $batch
 * @property int|null $printed_by
 * @property CarbonImmutable $printed_at
 */
class OrderPrint extends Model
{
    public const INVOICE = 'invoice';

    public const LABEL = 'label';

    public const KINDS = [self::INVOICE, self::LABEL];

    public $timestamps = false;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An order print is never changed.'));
        static::deleting(fn () => throw new LogicException('An order print is never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['printed_at' => 'immutable_datetime'];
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
    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }
}
