<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\References\ReferencePrefix;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a Partner owes Banij: for a storefront sale that came to less than the
 * product's wholesale price (D72), one per order, or a due Banij added by hand
 * (D122), which names no order but why it is owed and who added it.
 *
 * What it was raised for never changes. Staff may raise it, lower it, set it to
 * nothing or cancel it (D125): a raise is its own figure, a lowering is let go
 * of or given back, and each is an adjustment of its own
 * ({@see PartnerPayableAdjustment}). How much was recovered or undone moves only
 * with an entry that says so ({@see PartnerPayableEntry}), and the database
 * refuses more than was owed.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int $business_account_id
 * @property int|null $order_id
 * @property string $kind
 * @property PartnerPayableStatus $status
 * @property string $currency_code
 * @property Money $original_amount
 * @property Money $increased_amount raised by staff since (D125)
 * @property Money $recovered_amount
 * @property Money $reversed_amount
 * @property array{lines: list<array<string, mixed>>, breakdown?: array<string, mixed>} $details
 * @property string|null $reason
 * @property string|null $staff_reference
 * @property int|null $raised_by_id
 * @property string|null $idempotency_key
 * @property CarbonImmutable|null $settled_at
 * @property CarbonImmutable|null $reversed_at
 * @property CarbonImmutable $created_at
 * @property-read BusinessAccount $businessAccount
 * @property-read Order|null $order
 * @property-read User|null $raisedBy
 * @property-read Collection<int, PartnerPayableEntry> $entries
 * @property-read Collection<int, PartnerPayableAdjustment> $adjustments
 */
class PartnerPayable extends Model
{
    use HasPublicId;
    use HasReference;
    use HasStateMachine;

    public const WHOLESALE_SHORTFALL = 'wholesale_shortfall';

    /** Added by Banij by hand (D122). */
    public const MANUAL_DUE = 'manual_due';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PartnerPayableStatus::class,
            'original_amount' => MoneyCast::class,
            'increased_amount' => MoneyCast::class,
            'recovered_amount' => MoneyCast::class,
            'reversed_amount' => MoneyCast::class,
            'details' => 'array',
            'settled_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::PartnerPayable;
    }

    public function isManual(): bool
    {
        return $this->kind === self::MANUAL_DUE;
    }

    /** Everything it was ever raised by: first, and by staff since. */
    public function due(): Money
    {
        return $this->original_amount->plus($this->increased_amount);
    }

    /** What it stands at now: raised, less what was let go of or given back. */
    public function amount(): Money
    {
        return $this->due()->minus($this->reversed_amount);
    }

    /** What is still owed. */
    public function remaining(): Money
    {
        return $this->amount()->minus($this->recovered_amount);
    }

    /**
     * Undone by its sale alone, with no hand of staff in it: the sale itself no
     * longer leaves anything owing. A payable staff set to nothing or cancelled
     * still stands as charged.
     */
    public function wasUndoneBySale(): bool
    {
        if ($this->status !== PartnerPayableStatus::Reversed) {
            return false;
        }

        // A list loads whether each was adjusted at once, with `withExists`.
        $adjusted = $this->getAttribute('adjustments_exists');

        return ! (is_bool($adjusted) ? $adjusted : $this->adjustments()->exists());
    }

    /**
     * @param  Builder<PartnerPayable>  $query
     * @return Builder<PartnerPayable>
     */
    public function scopeOwed(Builder $query): Builder
    {
        return $query->whereIn('status', [PartnerPayableStatus::Pending->value, PartnerPayableStatus::PartiallyPaid->value]);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class)->withTrashed();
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
    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by_id');
    }

    /**
     * @return HasMany<PartnerPayableEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(PartnerPayableEntry::class)->orderBy('id');
    }

    /**
     * @return HasMany<PartnerPayableAdjustment, $this>
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(PartnerPayableAdjustment::class)->orderBy('id');
    }
}
