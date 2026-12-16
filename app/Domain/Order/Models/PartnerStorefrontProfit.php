<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\CollectionChannel;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Partner's profit on one Storefront order, and its way to their Wallet.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $business_account_id
 * @property string $currency_code
 * @property StorefrontProfitStatus $status
 * @property string|null $status_reason
 * @property CollectionChannel|null $collection_channel
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $collected_at
 * @property Money|null $collected_amount
 * @property int|null $cod_confirmed_by
 * @property CarbonImmutable|null $release_at
 * @property Money|null $selling_amount
 * @property Money|null $cost_amount
 * @property Money|null $profit_amount
 * @property int $formula_version the profit formula it was worked out under (see StorefrontProfitCalculator)
 * @property string|null $cod_charge_percent the COD fee rate it was worked out at, kept once credited (see CodFeeRate)
 * @property Money $released_amount
 * @property Money $topped_up_amount top-ups paid after the first credit, summed
 * @property Money $reversed_amount
 * @property CarbonImmutable|null $released_at
 * @property int|null $wallet_transaction_id
 * @property Money $legacy_credited_amount
 * @property int $attempts
 * @property CarbonImmutable|null $last_attempt_at
 * @property string|null $failure_message
 * @property string|null $review_hold `possible_duplicate` or `delivered_time_unproven`: a person must clear it
 * @property CarbonImmutable|null $review_hold_at
 * @property array<string, mixed>|null $breakdown the whole calculation, as it stood when last worked out
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read WalletTransaction|null $walletTransaction
 * @property-read PartnerPayable|null $payable
 * @property-read Collection<int, PartnerStorefrontProfitLine> $lines
 * @property-read Collection<int, PartnerStorefrontProfitReversal> $reversals
 * @property-read Collection<int, PartnerStorefrontProfitTopUp> $topUps
 */
class PartnerStorefrontProfit extends Model
{
    use HasPublicId, HasStateMachine;

    /** The hold between the authoritative Delivered time and the credit. */
    public const HOLD_HOURS = 24;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StorefrontProfitStatus::class,
            'collection_channel' => CollectionChannel::class,
            'delivered_at' => 'immutable_datetime',
            'collected_at' => 'immutable_datetime',
            'collected_amount' => MoneyCast::class,
            'release_at' => 'immutable_datetime',
            'selling_amount' => MoneyCast::class,
            'cost_amount' => MoneyCast::class,
            'profit_amount' => MoneyCast::class,
            'released_amount' => MoneyCast::class,
            'topped_up_amount' => MoneyCast::class,
            'reversed_amount' => MoneyCast::class,
            'released_at' => 'immutable_datetime',
            'legacy_credited_amount' => MoneyCast::class,
            'attempts' => 'integer',
            'last_attempt_at' => 'immutable_datetime',
            'review_hold_at' => 'immutable_datetime',
            'breakdown' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function stateAttribute(): string
    {
        return 'status';
    }

    /**
     * Whether its figures are fixed to the prices and fees it was settled on:
     * once it is credited, or once a sale below its wholesale price was charged
     * (D72). Until then they follow today's.
     */
    public function figuresAreFixed(): bool
    {
        return ! $this->status->isUnsettled()
            || ($this->exists && PartnerPayable::query()->where('order_id', $this->order_id)->exists());
    }

    /** The Wallet key that makes the credit happen at most once. */
    public function creditKey(): string
    {
        return 'partner-storefront-profit:'.$this->order->public_id;
    }

    /** Everything credited for this order: the first credit and any top-ups. */
    public function creditedTotal(): Money
    {
        return $this->released_amount->plus($this->topped_up_amount);
    }

    /**
     * What has been taken back of this profit: every reversal, posted or still
     * owed, but not one that was waived before it was taken.
     */
    public function claimedTotal(): Money
    {
        return $this->reversals()
            ->where('status', '!=', PartnerStorefrontProfitReversal::STATUS_WAIVED)
            ->get()
            ->reduce(fn (Money $sum, PartnerStorefrontProfitReversal $reversal) => $sum->plus($reversal->amount), Money::zero(Currency::from($this->currency_code)));
    }

    /** What has reached the Wallet and stayed there. */
    public function netCredited(): Money
    {
        return $this->creditedTotal()->minus($this->reversed_amount);
    }

    /**
     * What the Partner owes for this sale, when it came to less than its
     * wholesale price (D72).
     *
     * @return HasOne<PartnerPayable, $this>
     */
    public function payable(): HasOne
    {
        return $this->hasOne(PartnerPayable::class, 'order_id', 'order_id');
    }

    /**
     * Profits whose hold has ended and are waiting for the sweep.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDue(Builder $query, CarbonImmutable $now): Builder
    {
        return $query
            ->where('status', StorefrontProfitStatus::Holding->value)
            ->whereNotNull('release_at')
            ->where('release_at', '<=', $now);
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
     * @return BelongsTo<WalletTransaction, $this>
     */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    /**
     * @return HasMany<PartnerStorefrontProfitLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PartnerStorefrontProfitLine::class);
    }

    /**
     * @return HasMany<PartnerStorefrontProfitReversal, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(PartnerStorefrontProfitReversal::class);
    }

    /**
     * @return HasMany<PartnerStorefrontProfitTopUp, $this>
     */
    public function topUps(): HasMany
    {
        return $this->hasMany(PartnerStorefrontProfitTopUp::class);
    }
}
