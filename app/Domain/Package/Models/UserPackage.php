<?php

namespace App\Domain\Package\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account's subscription to a package (§8.2).
 *
 * @property int $id
 * @property string $public_id
 * @property int $business_account_id
 * @property int $package_id
 * @property int|null $renews_user_package_id
 * @property int|null $assigned_by who at Banij assigned it to an account still being set up (D109)
 * @property UserPackageStatus $status
 * @property SubscriptionSource $source
 * @property Money|null $paid_fee
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $grace_ends_at
 * @property CarbonImmutable|null $cancelled_at
 * @property array<string, mixed>|null $terms
 * @property CarbonImmutable|null $terms_captured_at
 */
class UserPackage extends Model
{
    use HasPublicId, HasStateMachine;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => UserPackageStatus::class,
            'source' => SubscriptionSource::class,
            'paid_fee' => MoneyCast::class,
            'started_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'grace_ends_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'terms' => 'array',
            'terms_captured_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * What this account actually bought (§8.1, §8.3).
     *
     * The snapshot taken when the subscription was created. Falls back to the
     * live package only for rows written before snapshots existed — granting
     * nothing there would strand real accounts mid-term, which is worse than
     * reading a row that may since have moved.
     */
    public function terms(): ?SubscriptionTerms
    {
        if (is_array($this->terms)) {
            return SubscriptionTerms::fromArray($this->terms);
        }

        $package = $this->package;

        return $package === null ? null : SubscriptionTerms::capture($package);
    }

    /**
     * Whether the terms were captured, rather than inferred from the package.
     */
    public function hasCapturedTerms(): bool
    {
        return $this->terms_captured_at !== null;
    }

    /**
     * Whether this subscription currently entitles the account to its features.
     *
     * A package inside its grace period still entitles: §8.4 puts a website into
     * a grace period rather than switching it off the moment the term ends, and
     * cutting entitlements at expiry would contradict that.
     */
    public function entitlesNow(): bool
    {
        if (! $this->status->entitles()) {
            return false;
        }

        $now = now();

        if ($this->started_at !== null && $now->lt($this->started_at)) {
            return false;
        }

        if ($this->expires_at === null) {
            return true;
        }

        $effectiveEnd = $this->grace_ends_at ?? $this->expires_at;

        return $now->lt($effectiveEnd);
    }

    /**
     * Past its term but still inside the grace period (§8.4).
     */
    /**
     * Whether this term is for a paid package (owner, 2026-12-26, D136): one
     * whose price, as captured, is above nothing, however it was got (bought,
     * assigned, paid outside). A paid package is never cancelled by the
     * partner or moved down, only up.
     */
    public function isPaidPackage(): bool
    {
        return $this->terms()?->fee->isPositive() ?? false;
    }

    public function isInGracePeriod(): bool
    {
        if ($this->expires_at === null || $this->grace_ends_at === null) {
            return false;
        }

        $now = now();

        return $now->gte($this->expires_at) && $now->lt($this->grace_ends_at);
    }

    /**
     * @param  Builder<UserPackage>  $query
     * @return Builder<UserPackage>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', UserPackageStatus::Active);
    }
}
