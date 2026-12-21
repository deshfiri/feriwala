<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Website\Models\Website;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An order a shopper began at a storefront's checkout and did not place (D99).
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property int $business_account_id
 * @property string $reference
 * @property UnfinishedOrderStatus $status
 * @property string|null $name
 * @property string $mobile
 * @property string|null $email
 * @property array<string, string>|null $shipping_address
 * @property list<array{sku: string, label: string, quantity: int}> $items
 * @property Money $goods_total
 * @property string $currency_code
 * @property string|null $resume_url
 * @property string|null $language
 * @property int $sms_count
 * @property CarbonImmutable|null $sms_sent_at
 * @property bool $sms_by_itself
 * @property int|null $order_id
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable $created_at
 * @property-read Website $website
 * @property-read BusinessAccount $businessAccount
 * @property-read Order|null $order
 */
class UnfinishedOrder extends Model
{
    use HasPublicId, HasStateMachine;

    /** A shopper gone this long has left; until then they may still be typing. */
    public const LEFT_AFTER_MINUTES = 30;

    /** Kept no longer than this after they were last there. */
    public const KEPT_DAYS = 30;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => UnfinishedOrderStatus::class,
            'shipping_address' => 'array',
            'items' => 'array',
            'goods_total' => MoneyCast::class,
            'sms_count' => 'integer',
            'sms_sent_at' => 'immutable_datetime',
            'sms_by_itself' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Those whose shopper has left: one still at the checkout is not unfinished.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLeft(Builder $query): Builder
    {
        return $query->where('last_seen_at', '<=', now()->subMinutes(self::LEFT_AFTER_MINUTES));
    }

    public function hasLeft(): bool
    {
        return $this->last_seen_at->lessThanOrEqualTo(now()->subMinutes(self::LEFT_AFTER_MINUTES));
    }

    /** @return BelongsTo<Website, $this> */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /** @return BelongsTo<BusinessAccount, $this> */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
