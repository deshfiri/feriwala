<?php

namespace App\Domain\Billing\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Billing\Enums\CouponAudience;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Referral\Data\RewardRule;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RoundingMode;

/**
 * A coupon or promotional discount (§9).
 *
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property CouponModule $module
 * @property string $name
 * @property string|null $description
 * @property DiscountType $discount_type
 * @property int $value a percentage coupon's rate, in basis points
 * @property Money|null $amount a fixed coupon's amount, flat Taka (D118)
 * @property string $currency_code
 * @property CouponScope $applies_to
 * @property list<string>|null $purchases the package purchases it works on (D124)
 * @property bool $automatic applies itself when no code is typed (D124)
 * @property int $priority the higher first, when two automatic coupons give the same
 * @property int|null $package_id
 * @property Money|null $minimum_spend
 * @property int|null $minimum_quantity a wholesale coupon's least number of pieces (D124)
 * @property Money|null $maximum_discount
 * @property int|null $usage_limit
 * @property int|null $per_account_limit
 * @property CouponAudience $audience
 * @property bool $assigned_only
 * @property Money|null $budget_total null is no budget, never ৳0 (D124)
 * @property Money|null $budget_daily
 * @property Money|null $budget_per_partner
 * @property CouponOverLimit $over_limit
 * @property bool $give_back_on_refund
 * @property int $version
 * @property int $redeemed_count
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_until
 * @property bool $is_active
 * @property CarbonImmutable|null $archived_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property-read Package|null $package
 */
class Coupon extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * A coupon made without a module takes the one its scope belongs to
     * (D124), so a wholesale-scope coupon is never filed as a package one.
     */
    protected static function booted(): void
    {
        static::creating(function (self $coupon): void {
            if ($coupon->getAttribute('module') === null && $coupon->getAttribute('applies_to') !== null) {
                $coupon->setAttribute('module', CouponModule::forScope($coupon->applies_to));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'module' => CouponModule::class,
            'discount_type' => DiscountType::class,
            'applies_to' => CouponScope::class,
            'value' => 'integer',
            'amount' => MoneyCast::class,
            'minimum_spend' => MoneyCast::class,
            'maximum_discount' => MoneyCast::class,
            'minimum_quantity' => 'integer',
            'usage_limit' => 'integer',
            'per_account_limit' => 'integer',
            'audience' => CouponAudience::class,
            'assigned_only' => 'boolean',
            'purchases' => 'array',
            'automatic' => 'boolean',
            'priority' => 'integer',
            'budget_total' => MoneyCast::class,
            'budget_daily' => MoneyCast::class,
            'budget_per_partner' => MoneyCast::class,
            'over_limit' => CouponOverLimit::class,
            'give_back_on_refund' => 'boolean',
            'version' => 'integer',
            'redeemed_count' => 'integer',
            'effective_from' => 'immutable_datetime',
            'effective_until' => 'immutable_datetime',
            'is_active' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /**
     * @return HasMany<CouponPartner, $this>
     */
    public function partners(): HasMany
    {
        return $this->hasMany(CouponPartner::class);
    }

    /**
     * @return HasMany<CouponPackage, $this>
     */
    public function packageRules(): HasMany
    {
        return $this->hasMany(CouponPackage::class);
    }

    /**
     * @return HasMany<CouponProduct, $this>
     */
    public function productRules(): HasMany
    {
        return $this->hasMany(CouponProduct::class);
    }

    /**
     * @return HasMany<CouponCategory, $this>
     */
    public function categoryRules(): HasMany
    {
        return $this->hasMany(CouponCategory::class);
    }

    /**
     * Whether it works on this kind of package purchase. A package coupon
     * that names none works on a new package only, as every coupon did
     * before purchases could be chosen.
     */
    public function worksOn(CouponPurchase $purchase): bool
    {
        return in_array($purchase->value, $this->purchases ?? [CouponPurchase::Activation->value], true);
    }

    /**
     * @return HasMany<CouponAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(CouponAssignment::class);
    }

    /**
     * @return HasMany<CouponVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(CouponVersion::class);
    }

    /**
     * @return HasMany<CouponEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(CouponEvent::class);
    }

    /**
     * Only one module's coupons (D124).
     *
     * @param  Builder<self>  $query
     */
    public function scopeInModule(Builder $query, CouponModule $module): void
    {
        $query->where('module', $module->value);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Find a coupon by the code somebody typed.
     *
     * Case-insensitive and trimmed, because a code read off a poster arrives
     * with whatever capitals and spaces the reader used.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithCode(Builder $query, string $code): void
    {
        $query->whereRaw('lower(code) = ?', [mb_strtolower(trim($code))]);
    }

    /**
     * Whether the coupon's own window is open.
     *
     * Only the window and the switch. Whether *this account* may use it on
     * *this quote* is a longer question, and it lives in the validator where
     * the refusal can say which part failed.
     */
    public function isOpen(?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now();

        return $this->is_active
            && $this->archived_at === null
            && $this->effective_from->lte($at)
            && ($this->effective_until === null || $this->effective_until->gt($at));
    }

    /**
     * Slots left against the overall limit, or null when unlimited.
     */
    public function remainingUses(): ?int
    {
        return $this->usage_limit === null
            ? null
            : max($this->usage_limit - $this->redeemed_count, 0);
    }

    /**
     * How many times this account already holds or has used it.
     */
    public function usesBy(int $businessAccountId): int
    {
        return $this->redemptions()
            ->where('business_account_id', $businessAccountId)
            ->whereIn('status', RedemptionStatus::counting())
            ->count();
    }

    /**
     * What this coupon takes off a given base.
     *
     * A percentage coupon's rate is in basis points (10 000 = 100%), a fixed
     * coupon's amount flat Taka (D118). Percentages are **rounded down**, so a
     * discount is never a unit more generous than the rate says. A cap applies
     * afterwards, and the result never exceeds the base: a coupon cannot turn
     * a sale into a payout.
     */
    public function discountOn(Money $base): Money
    {
        $currency = $base->currency;

        $raw = $this->discount_type === DiscountType::Percentage
            ? $base->percentage(self::percentFromBasisPoints($this->value), RoundingMode::TowardsZero)
            : ($this->amount ?? Money::zero($currency));

        $cap = $this->maximum_discount;

        if ($cap !== null && $cap->isPositive() && $raw->greaterThan($cap)) {
            $raw = $cap;
        }

        return $raw->greaterThan($base) ? $base : $raw;
    }

    /**
     * A basis-point count as a percent decimal string, e.g. `1234` → `"12.34"`,
     * without a float — {@see Money::percentage()} divides by 100 itself, so
     * this only needs to place the decimal point two digits from bps' own
     * scale. Mirrors {@see RewardRule}.
     */
    private static function percentFromBasisPoints(int $basisPoints): string
    {
        return sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100);
    }

    public function currency(): Currency
    {
        return Currency::from($this->currency_code);
    }
}
