<?php

namespace App\Domain\Billing\Models;

use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A coupon staff gave one partner (D124), with its own end and its own number
 * of uses. Revoking it keeps the row: who was given what, and when it was taken
 * back, stays readable.
 *
 * @property int $id
 * @property string $public_id
 * @property int $coupon_id
 * @property int $business_account_id
 * @property int|null $uses_allowed null: the coupon's own limit per partner
 * @property CarbonImmutable|null $expires_at
 * @property string|null $note
 * @property int|null $assigned_by
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $revoked_by
 * @property CarbonImmutable|null $created_at
 * @property-read Coupon $coupon
 * @property-read BusinessAccount $businessAccount
 * @property-read User|null $assigner
 */
class CouponAssignment extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'uses_allowed' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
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
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /**
     * Not revoked, and not past its own end.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query, ?CarbonImmutable $at = null): void
    {
        $at ??= CarbonImmutable::now();

        $query->whereNull('revoked_at')
            ->where(fn (Builder $open) => $open->whereNull('expires_at')->orWhere('expires_at', '>', $at));
    }

    public function isLive(?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now();

        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->gt($at));
    }

    /** Uses held or made through this assignment. */
    public function usesSoFar(): int
    {
        return $this->redemptions()->whereIn('status', RedemptionStatus::counting())->count();
    }
}
