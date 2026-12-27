<?php

namespace App\Domain\PlatformFee\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * A Platform fee taken, or given back (D140), and what it came from. Written
 * once, never edited, never deleted: a fee that changes is a new entry for the
 * difference.
 *
 * @property int $id
 * @property string $public_id
 * @property int $platform_fee_id
 * @property PlatformFeeCategory $category
 * @property string $track the sale itself, or one exchange of it
 * @property string $type
 * @property string $cause
 * @property string $currency_code
 * @property string $percent
 * @property Money $base_amount the products this entry's fee is on
 * @property Money $amount always positive; the type says which way
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property int|null $wallet_transaction_id
 * @property int|null $supplier_ledger_entry_id a vendor's own wallet entry, for a vendor's fee
 * @property string $idempotency_key
 * @property CarbonImmutable $created_at
 * @property-read PlatformFee $platformFee
 * @property-read WalletTransaction|null $walletTransaction
 * @property-read SupplierLedgerEntry|null $supplierLedgerEntry
 * @property-read Model|null $subject
 */
class PlatformFeeEntry extends Model
{
    use HasPublicId;

    public const COLLECTED = 'collected';

    public const REFUNDED = 'refunded';

    /** The order's own products. An exchange of them is settled beside it. */
    public const SALE = 'sale';

    /** Taken, with the sale's profit or the loss it left, with what Banij paid a vendor, or with a wholesale order's payment. */
    public const SETTLED = 'settled';

    /** More of it, or less: a paid wholesale order's products, quantities, prices or discount changed. */
    public const CHANGED = 'changed';

    /** Given back: products came back, or were not kept. */
    public const RETURNED = 'returned';

    /** Given back: the order was cancelled. */
    public const CANCELLED = 'cancelled';

    /** Taken on a sale that came to nothing, which has since come to something again: taken when that is paid. */
    public const REOPENED = 'reopened';

    /** The price difference of an exchange. */
    public const EXCHANGED = 'exchanged';

    /** Taken with what a Partner owes for an order paid to their own gateway (D36). */
    public const RECEIVABLE = 'receivable';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => PlatformFeeCategory::class,
            'base_amount' => MoneyCast::class,
            'amount' => MoneyCast::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A Platform fee entry is a record of money and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A Platform fee entry is a record of money and cannot be removed.'));
    }

    /** What it adds to the fee: below zero when it was given back. */
    public function signedAmount(): Money
    {
        return $this->type === self::REFUNDED ? $this->amount->negated() : $this->amount;
    }

    /**
     * @return BelongsTo<PlatformFee, $this>
     */
    public function platformFee(): BelongsTo
    {
        return $this->belongsTo(PlatformFee::class);
    }

    /**
     * @return BelongsTo<WalletTransaction, $this>
     */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    /**
     * @return BelongsTo<SupplierLedgerEntry, $this>
     */
    public function supplierLedgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierLedgerEntry::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
