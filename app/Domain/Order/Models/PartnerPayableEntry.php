<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One thing that happened to what a Partner owes (D72): an amount recovered from
 * the wallet, given back to it, or let go because the sale was undone. Written
 * once, never edited, never deleted.
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_payable_id
 * @property string $type
 * @property string|null $method
 * @property string $currency_code
 * @property Money $amount
 * @property int|null $wallet_transaction_id
 * @property int|null $actor_id
 * @property string|null $reason
 * @property string $idempotency_key
 * @property CarbonImmutable $created_at
 * @property-read PartnerPayable $payable
 * @property-read WalletTransaction|null $walletTransaction
 * @property-read User|null $actor
 */
class PartnerPayableEntry extends Model
{
    use HasPublicId;

    /** Taken from the wallet. */
    public const RECOVERED = 'recovered';

    /** Taken before, and given back. */
    public const RETURNED = 'returned';

    /** No longer owed, and never taken. */
    public const REVERSED = 'reversed';

    /** Raised by staff (D126): more is owed than before. */
    public const INCREASED = 'increased';

    /** Taken by Banij as soon as the wallet had it. */
    public const AUTOMATIC = 'automatic';

    /** Paid by the Partner, who pressed the button. */
    public const BY_PARTNER = 'by_partner';

    /** Raised, lowered, given back or cancelled by Banij, with the reason given (D122, D126). */
    public const BY_STAFF = 'by_staff';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class, 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A payable entry is a record of money and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A payable entry is a record of money and cannot be removed.'));
    }

    /**
     * @return BelongsTo<PartnerPayable, $this>
     */
    public function payable(): BelongsTo
    {
        return $this->belongsTo(PartnerPayable::class, 'partner_payable_id');
    }

    /**
     * @return BelongsTo<WalletTransaction, $this>
     */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
