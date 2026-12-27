<?php

namespace App\Domain\PlatformFee\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Models\Order;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * The Platform fee one order was paid under (D140): its rate, the other payment
 * method's rate that day, and what it came to. Written when the order is paid and
 * never changed. An order without one is still awaiting payment, and follows the
 * rate in force, or was paid before the Platform fee and stays under the COD fee:
 * {@see PlatformFeeTerms} says which.
 *
 * A wholesale order's is written when it is **placed**, also at 0%, because it is part of
 * what the order is paid with: {@see WholesalePlatformFee}. It has no other method's rate,
 * for it is the same however the order is paid; one without entries was never paid.
 *
 * A vendor's is kept the same way, on what Banij owes them instead of on an order: it
 * has a payable and a vendor, and no order, partner or payment method.
 *
 * What the fee comes to **now** follows the order's products and is worked out
 * from them at this rate; what was taken and given back is in the entries.
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $order_id null for a vendor's
 * @property int|null $business_account_id null for a vendor's
 * @property int|null $supplier_payable_id only a vendor's
 * @property int|null $supplier_id only a vendor's
 * @property PlatformFeeCategory $category
 * @property string|null $payment_method null for a vendor's and a wholesale order's
 * @property string $percent
 * @property int $rate_version
 * @property PlatformFeeCategory|null $other_category
 * @property string|null $other_percent
 * @property int|null $other_rate_version
 * @property string $currency_code
 * @property Money $base_amount
 * @property Money $amount
 * @property CarbonImmutable $created_at
 * @property-read Order|null $order
 * @property-read BusinessAccount|null $businessAccount
 * @property-read SupplierPayable|null $supplierPayable
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, PlatformFeeEntry> $entries
 */
class PlatformFee extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => PlatformFeeCategory::class,
            'other_category' => PlatformFeeCategory::class,
            'rate_version' => 'integer',
            'other_rate_version' => 'integer',
            'base_amount' => MoneyCast::class,
            'amount' => MoneyCast::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The Platform fee something was paid under cannot be changed.'));
        static::deleting(fn () => throw new LogicException('The Platform fee something was paid under cannot be removed.'));
    }

    /** The order's own rate for how it is paid now; a vendor's has only the one. */
    public function percentFor(?string $paymentMethod): string
    {
        return $paymentMethod === $this->payment_method ? $this->percent : ($this->other_percent ?? $this->percent);
    }

    public function categoryFor(?string $paymentMethod): PlatformFeeCategory
    {
        return $paymentMethod === $this->payment_method ? $this->category : ($this->other_category ?? $this->category);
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
     * @return BelongsTo<SupplierPayable, $this>
     */
    public function supplierPayable(): BelongsTo
    {
        return $this->belongsTo(SupplierPayable::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<PlatformFeeEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(PlatformFeeEntry::class)->orderBy('id');
    }
}
