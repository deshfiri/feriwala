<?php

namespace App\Domain\Risk\Models;

use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One blocked or trusted customer number, internet address or device (D47).
 *
 * Banij's own when it names no account; otherwise one Partner's, for their
 * shops only and for numbers only.
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $business_account_id
 * @property RiskListKind $kind
 * @property RiskListEffect $effect
 * @property string $value_hash
 * @property string $label
 * @property string|null $reason
 * @property CarbonImmutable|null $expires_at
 * @property int|null $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read BusinessAccount|null $businessAccount
 * @property-read User|null $creator
 */
class RiskListEntry extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => RiskListKind::class,
            'effect' => RiskListEffect::class,
            'label' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Entries still in force.
     *
     * @param  Builder<RiskListEntry>  $query
     */
    public function scopeInForce(Builder $query): void
    {
        $query->where(fn (Builder $inner) => $inner->whereNull('expires_at')->orWhere('expires_at', '>', now()));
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
