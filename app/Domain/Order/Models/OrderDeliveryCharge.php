<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * What a delivery outcome costs, and who bears it (D55).
 *
 * Immutable in what it is: the database locks its order, kind, party, amount
 * and key, and refuses to delete it. Only where it stands moves, the way
 * {@see DeliveryChargeStatus} allows. A mistake is answered by a reversal row
 * pointing at the charge it puts right.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int|null $order_delivery_outcome_id
 * @property int $business_account_id
 * @property DeliveryChargeKind $kind
 * @property string $entry_type
 * @property int|null $reverses_charge_id
 * @property ChargeParty $party
 * @property Money $amount
 * @property string $currency_code
 * @property DeliveryChargeStatus $status
 * @property int|null $wallet_transaction_id
 * @property string $reason
 * @property int|null $actor_id
 * @property string $idempotency_key
 * @property CarbonImmutable $posted_at
 * @property CarbonImmutable|null $settled_at
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read OrderDeliveryOutcome|null $outcome
 * @property-read WalletTransaction|null $walletTransaction
 */
class OrderDeliveryCharge extends Model
{
    use HasPublicId;

    public const CHARGE = 'charge';

    public const REVERSAL = 'reversal';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new RuntimeException('A delivery charge is never deleted: a correction is a reversal row.');
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => DeliveryChargeKind::class,
            'party' => ChargeParty::class,
            'amount' => MoneyCast::class,
            'status' => DeliveryChargeStatus::class,
            'posted_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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

    /** @return BelongsTo<OrderDeliveryOutcome, $this> */
    public function outcome(): BelongsTo
    {
        return $this->belongsTo(OrderDeliveryOutcome::class, 'order_delivery_outcome_id');
    }

    /** @return BelongsTo<WalletTransaction, $this> */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function isReversal(): bool
    {
        return $this->entry_type === self::REVERSAL;
    }

    /**
     * What a reduced collection left the Partner owing, charged to them (D55), while it stands.
     *
     * @param  Builder<OrderDeliveryCharge>  $query
     * @return Builder<OrderDeliveryCharge>
     */
    public function scopeCodShortfall(Builder $query): Builder
    {
        return $query
            ->where('order_delivery_charges.kind', DeliveryChargeKind::CodShortfall->value)
            ->where('order_delivery_charges.entry_type', self::CHARGE)
            ->where('order_delivery_charges.status', '!=', DeliveryChargeStatus::Reversed->value);
    }

    /** A charge that still stands: not a reversal, and not reversed. */
    public function isLive(): bool
    {
        return ! $this->isReversal() && $this->status->stands();
    }
}
