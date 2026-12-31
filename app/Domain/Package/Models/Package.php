<?php

namespace App\Domain\Package\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasSlug;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Data\PackageDiscount;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Enums\PackageFeature;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One package an account can hold (§8).
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $short_description
 * @property string|null $description
 * @property string|null $short_description_bn
 * @property string|null $badge a word on the card such as "Best value" (D136)
 * @property string|null $badge_bn
 * @property array<int, array{en: string, bn: string|null}>|null $card_lines the card's own lines (D136)
 * @property int|null $builds_on_package_id the package whose card this one says it includes (D136)
 * @property Money $fee the regular price
 * @property Money|null $registration_fee
 * @property Money|null $renewal_fee
 * @property Money|null $minimum_price the least it may be sold for; no coupon goes below it (D124)
 * @property Money $required_deposit
 * @property Money $minimum_balance
 * @property string $currency_code
 * @property int|null $validity_days
 * @property string|null $renewal_frequency
 * @property int|null $grace_period_days
 * @property CarbonImmutable|null $available_from
 * @property CarbonImmutable|null $available_until
 * @property bool $offer_enabled
 * @property string|null $offer_registration_percent what its offer takes off for a new partner, as a percentage (D156)
 * @property Money|null $offer_registration_amount the same in Taka, when it was set that way; never both
 * @property string|null $offer_upgrade_percent what it takes off the difference for a partner moving up
 * @property Money|null $offer_upgrade_amount the same in Taka; never both. Read them with {@see self::discount()}
 * @property CarbonImmutable|null $offer_starts_at
 * @property CarbonImmutable|null $offer_ends_at null: until someone ends it
 * @property string|null $offer_logged_status what the audit log was last told; read {@see self::price()} instead
 * @property bool $is_active
 * @property bool $is_public
 * @property int $sort_order
 * @property CarbonImmutable|null $deleted_at
 * @property-read int|null $subscriptions_count
 */
class Package extends Model
{
    use HasPublicId, HasSlug, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee' => MoneyCast::class,
            'registration_fee' => MoneyCast::class,
            'renewal_fee' => MoneyCast::class,
            'minimum_price' => MoneyCast::class,
            'required_deposit' => MoneyCast::class,
            'minimum_balance' => MoneyCast::class,
            'offer_enabled' => 'boolean',
            'offer_registration_percent' => 'decimal:2',
            'offer_registration_amount' => MoneyCast::class,
            'offer_upgrade_percent' => 'decimal:2',
            'offer_upgrade_amount' => MoneyCast::class,
            'offer_starts_at' => 'immutable_datetime',
            'offer_ends_at' => 'immutable_datetime',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'validity_days' => 'integer',
            'grace_period_days' => 'integer',
            'available_from' => 'immutable_datetime',
            'available_until' => 'immutable_datetime',
            'card_lines' => 'array',
        ];
    }

    /**
     * Routing uses the slug; `public_id` remains for API payloads.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * The package this one's card says it includes: "Everything in Banij Pro,
     * plus" (D136). Words on the card only; it grants nothing.
     *
     * @return BelongsTo<Package, $this>
     */
    public function buildsOn(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'builds_on_package_id');
    }

    /**
     * @return HasMany<PackageFeatureValue, $this>
     */
    public function features(): HasMany
    {
        return $this->hasMany(PackageFeatureValue::class);
    }

    /**
     * @return HasMany<PackageCharge, $this>
     */
    public function charges(): HasMany
    {
        return $this->hasMany(PackageCharge::class);
    }

    /**
     * Accounts that have bought this package (§8.2).
     *
     * What the archive guard counts, and why a retired package's row survives:
     * a subscription names the package it was for, and deleting the row would
     * take the meaning of every payment and invoice with it (§36.2).
     *
     * @return HasMany<UserPackage, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(UserPackage::class);
    }

    /**
     * The value of one entitlement, falling back to the feature's own default.
     *
     * Falling back rather than returning null means a caller never has to guess
     * what a missing row meant, and a package that forgets a feature grants
     * nothing rather than everything.
     */
    public function feature(PackageFeature $feature): bool|int|string|null
    {
        $row = $this->features->firstWhere('feature', $feature->value);

        if ($row === null) {
            return $feature->default();
        }

        return $feature->type()->cast($row->value);
    }

    /**
     * What it costs in this purchase, now or at `$at`: the offer price while one
     * runs that covers it, else the regular price (D156). Read this, never
     * `fee`, for what a buyer pays. Moving up, the offer comes off `$owed`.
     */
    public function price(CouponPurchase $purchase, ?CarbonImmutable $at = null, ?Money $owed = null): PackagePrice
    {
        return PackagePrice::of($this, $purchase, $at, $owed);
    }

    /**
     * What its offer takes off in this purchase, running or not; null when it is
     * not for it. A renewal, whenever it is made, keeps the regular price.
     */
    public function discount(CouponPurchase $purchase): ?PackageDiscount
    {
        return match ($purchase) {
            CouponPurchase::Activation => PackageDiscount::of($this->offer_registration_percent, $this->offer_registration_amount),
            CouponPurchase::Upgrade => PackageDiscount::of($this->offer_upgrade_percent, $this->offer_upgrade_amount),
            CouponPurchase::Renewal, CouponPurchase::Reactivation => null,
        };
    }

    /**
     * Whether this package is on sale right now (§8.1).
     */
    public function isAvailable(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $now = now();

        if ($this->available_from !== null && $now->lt($this->available_from)) {
            return false;
        }

        return $this->available_until === null || $now->lt($this->available_until);
    }

    /**
     * @param  Builder<Package>  $query
     * @return Builder<Package>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q
                ->whereNull('available_from')
                ->orWhere('available_from', '<=', now()))
            ->where(fn (Builder $q) => $q
                ->whereNull('available_until')
                ->orWhere('available_until', '>', now()))
            ->orderBy('sort_order');
    }

    /**
     * @param  Builder<Package>  $query
     * @return Builder<Package>
     */
    public function scopePubliclyListed(Builder $query): Builder
    {
        // The id settles equal positions, so editing a package never moves its card.
        return $query->available()->where('is_public', true)->orderBy('id');
    }
}
