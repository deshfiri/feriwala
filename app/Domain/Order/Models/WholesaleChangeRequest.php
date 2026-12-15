<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Enums\WholesaleChangeMethod;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to a paid wholesale order that waits for money (D70): exactly what
 * was asked, what it came to when it was asked, and how it is being paid for.
 * None of that is ever rewritten; only where it stands moves. Never deleted.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $business_account_id
 * @property int $requested_by
 * @property int $base_revision the order's revision the business was looking at
 * @property array<string, mixed> $request {@see OrderAmendment::toSnapshot()}
 * @property string $reason
 * @property string $currency_code
 * @property Money $total_before
 * @property Money $total_after
 * @property Money $amount_due
 * @property Money $wallet_amount
 * @property Money $online_amount
 * @property WholesaleChangeMethod $method
 * @property WholesaleChangeStatus $status
 * @property int|null $payment_id
 * @property int|null $wallet_claim_id
 * @property int|null $order_revision_id
 * @property string $idempotency_key
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $closed_reason
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read User $requestedBy
 * @property-read Payment|null $payment
 * @property-read WalletTransaction|null $walletClaim
 * @property-read OrderRevision|null $revision
 */
class WholesaleChangeRequest extends Model
{
    use HasPublicId;
    use HasStateMachine;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_revision' => 'integer',
            'request' => 'array',
            'total_before' => MoneyCast::class,
            'total_after' => MoneyCast::class,
            'amount_due' => MoneyCast::class,
            'wallet_amount' => MoneyCast::class,
            'online_amount' => MoneyCast::class,
            'method' => WholesaleChangeMethod::class,
            'status' => WholesaleChangeStatus::class,
            'expires_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** The change as asked, to be worked out again against the order as it stands. */
    public function amendment(): OrderAmendment
    {
        return OrderAmendment::fromSnapshot($this->request, $this->reason, $this->base_revision, 'change-'.$this->public_id);
    }

    /** Whether `$request` is this very change: the same order, as it stood, and the same things asked. */
    public function asksFor(OrderAmendment $request): bool
    {
        // Compared as data: the database keeps an object's keys in an order of its own.
        return $this->base_revision === $request->details->baseRevision
            && $this->request == json_decode((string) json_encode($request->toSnapshot()), true);
    }

    /**
     * @param  Builder<WholesaleChangeRequest>  $query
     * @return Builder<WholesaleChangeRequest>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', WholesaleChangeStatus::open());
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
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<WalletTransaction, $this>
     */
    public function walletClaim(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_claim_id');
    }

    /**
     * @return BelongsTo<OrderRevision, $this>
     */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(OrderRevision::class, 'order_revision_id');
    }
}
