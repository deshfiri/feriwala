<?php

namespace App\Domain\PlatformFee\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Models\Order;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * The Platform fee one order was placed under (D140): its rate, the other payment
 * method's rate that day, and what it came to. Written with the order and never
 * changed. An order without one was placed before the Platform fee and stays
 * under the COD fee.
 *
 * What the fee comes to **now** follows the order's products and is worked out
 * from them at this rate; what was taken and given back is in the entries.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $business_account_id
 * @property PlatformFeeCategory $category
 * @property string $payment_method
 * @property string $percent
 * @property int $rate_version
 * @property PlatformFeeCategory|null $other_category
 * @property string|null $other_percent
 * @property int|null $other_rate_version
 * @property string $currency_code
 * @property Money $base_amount
 * @property Money $amount
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read Collection<int, PlatformFeeEntry> $entries
 */
class PlatformFee extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => PlatformFeeCategory::class,
            'other_category' => PlatformFeeCategory::class,
            'rate_version' => 'integer',
            'other_rate_version' => 'integer',
            'base_amount' => MoneyCast::class,
            'amount' => MoneyCast::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The Platform fee an order was placed under cannot be changed.'));
        static::deleting(fn () => throw new LogicException('The Platform fee an order was placed under cannot be removed.'));
    }

    /** The order's own rate for how it is paid now. */
    public function percentFor(string $paymentMethod): string
    {
        return $paymentMethod === $this->payment_method ? $this->percent : ($this->other_percent ?? $this->percent);
    }

    public function categoryFor(string $paymentMethod): PlatformFeeCategory
    {
        return $paymentMethod === $this->payment_method ? $this->category : ($this->other_category ?? $this->category);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return HasMany<PlatformFeeEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(PlatformFeeEntry::class)->orderBy('id');
    }
}
