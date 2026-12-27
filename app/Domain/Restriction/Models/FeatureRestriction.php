<?php

namespace App\Domain\Restriction\Models;

use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One feature of a partner, a vendor or a customer's number stopped by staff
 * (D137). Never deleted:
 * removing it or its time running out closes it, and the closed rows are its
 * history.
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $business_account_id
 * @property int|null $supplier_id
 * @property int|null $restricted_customer_id
 * @property RestrictedFeature $feature
 * @property string $reason
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property int|null $applied_by
 * @property CarbonImmutable|null $changed_at
 * @property int|null $changed_by
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_kind
 * @property int|null $ended_by
 * @property string|null $end_reason
 */
class FeatureRestriction extends Model
{
    use HasPublicId;

    public const ENDED_REMOVED = 'removed';

    public const ENDED_EXPIRED = 'expired';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'feature' => RestrictedFeature::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    /**
     * Restrictions in force now: not closed, and not past their end. Read from
     * the clock, so one stops the moment it ends whether or not the sweep that
     * closes it has run.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInForce(Builder $query): void
    {
        $query->whereNull('ended_at')
            ->where(fn (Builder $open) => $open->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * The restrictions of one partner, vendor or customer.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOf(Builder $query, BusinessAccount|Supplier|RestrictedCustomer $subject): void
    {
        // A customer never restricted yet has none; never "where the key is null".
        if (! $subject->exists) {
            $query->whereRaw('false');

            return;
        }

        match (true) {
            $subject instanceof Supplier => $query->where('supplier_id', $subject->id),
            $subject instanceof RestrictedCustomer => $query->where('restricted_customer_id', $subject->id),
            default => $query->where('business_account_id', $subject->id),
        };
    }

    /** Who it restricts. */
    public function subject(): BusinessAccount|Supplier|RestrictedCustomer|null
    {
        return match (true) {
            $this->supplier_id !== null => $this->supplier,
            $this->restricted_customer_id !== null => $this->restrictedCustomer,
            default => $this->businessAccount,
        };
    }

    /** One key per owner, to group a sweep's rows by. */
    public function subjectKey(): string
    {
        return match (true) {
            $this->supplier_id !== null => 's'.$this->supplier_id,
            $this->restricted_customer_id !== null => 'c'.$this->restricted_customer_id,
            default => 'a'.$this->business_account_id,
        };
    }

    /** 'partner', 'vendor' or 'customer'. */
    public function subjectKind(): string
    {
        return match (true) {
            $this->supplier_id !== null => 'vendor',
            $this->restricted_customer_id !== null => 'customer',
            default => 'partner',
        };
    }

    public function isInForce(): bool
    {
        return $this->ended_at === null && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /** @return BelongsTo<User, $this> */
    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** @return BelongsTo<BusinessAccount, $this> */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<RestrictedCustomer, $this> */
    public function restrictedCustomer(): BelongsTo
    {
        return $this->belongsTo(RestrictedCustomer::class);
    }
}
