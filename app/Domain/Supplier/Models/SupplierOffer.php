<?php

namespace App\Domain\Supplier\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Supplier\Enums\OfferOrigin;
use App\Domain\Supplier\Enums\OfferStatus;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\References\ReferencePrefix;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One Supplier's independently-priced, independently-stocked claim on one
 * catalogue product or variation (D25, P13-14, P13-15).
 *
 * **One product variation may carry several offers**, one per Supplier who
 * supplies it. Each keeps its own rate, its own availability, and can be
 * suspended without touching any other Supplier's offer on the same
 * variation — approving a second Supplier for a product a first Supplier
 * already supplies must never overwrite the first one's figures.
 *
 * `supplier_rate` is commercially confidential in the way a wholesale
 * cost price is (D12, D25): visible only to the owning Supplier and to staff
 * holding `supplier_pricing.view`. `platform_rate` is the only figure a
 * Client/Partner or a Partner Website ever sees.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int $supplier_id
 * @property int $product_id
 * @property int|null $product_variant_id
 * @property int|null $originating_listing_item_id
 * @property OfferStatus $status
 * @property bool $is_available the vendor can supply it now (D131); unavailable offers take no new allocation
 * @property CarbonImmutable|null $availability_changed_at
 * @property CarbonImmutable|null $availability_requested_at the vendor asked Banij to make it available again
 * @property string|null $availability_request_note
 * @property OfferOrigin $origin
 * @property int|null $assigned_by
 * @property CarbonImmutable|null $assigned_at
 * @property bool $is_preferred
 * @property bool $wholesale_enabled
 * @property bool $partner_selling_enabled
 * @property Money $supplier_rate
 * @property Money $platform_rate
 * @property string $currency_code
 * @property SupplyMode $supply_mode
 * @property int|null $lead_time_days
 * @property int|null $fulfilment_capacity
 * @property CarbonImmutable|null $expected_availability_at
 * @property int|null $activated_by
 * @property CarbonImmutable|null $activated_at
 * @property int|null $suspended_by
 * @property CarbonImmutable|null $suspended_at
 * @property-read Supplier $supplier
 * @property-read Product $product
 * @property-read ProductVariant|null $variant
 * @property-read SupplierOfferStock|null $stock
 * @property-read Collection<int, SupplierOfferPriceChange> $priceHistory
 */
class SupplierOffer extends Model
{
    use HasPublicId, HasReference;

    protected $guarded = [];

    protected $attributes = [
        'status' => OfferStatus::Active->value,
        'origin' => OfferOrigin::SupplierListing->value,
        'is_preferred' => false,
        'wholesale_enabled' => false,
        'partner_selling_enabled' => false,
        'currency_code' => 'BDT',
        'supply_mode' => SupplyMode::ReadyStock->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OfferStatus::class,
            'origin' => OfferOrigin::class,
            'assigned_at' => 'immutable_datetime',
            'is_preferred' => 'boolean',
            'is_available' => 'boolean',
            'availability_changed_at' => 'immutable_datetime',
            'availability_requested_at' => 'immutable_datetime',
            'wholesale_enabled' => 'boolean',
            'partner_selling_enabled' => 'boolean',
            'supplier_rate' => MoneyCast::class,
            'platform_rate' => MoneyCast::class,
            'supply_mode' => SupplyMode::class,
            'lead_time_days' => 'integer',
            'fulfilment_capacity' => 'integer',
            'expected_availability_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::SupplierOffer;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The Product this offer supplies, archived or not. An offer outlives its
     * Product being archived (soft-deleted), and every screen that lists offers
     * still has to name it, as OrderItem and StockItem already do.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * @return BelongsTo<SupplierProductListingItem, $this>
     */
    public function originatingListingItem(): BelongsTo
    {
        return $this->belongsTo(SupplierProductListingItem::class, 'originating_listing_item_id');
    }

    /**
     * The staff member who assigned this Product to the Supplier, when it was
     * assigned rather than listed.
     *
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    /**
     * @return HasOne<SupplierOfferStock, $this>
     */
    public function stock(): HasOne
    {
        return $this->hasOne(SupplierOfferStock::class);
    }

    /**
     * @return HasMany<SupplierOfferPriceChange, $this>
     */
    public function priceHistory(): HasMany
    {
        return $this->hasMany(SupplierOfferPriceChange::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    /**
     * @return HasMany<SupplierStockUpdate, $this>
     */
    public function stockUpdates(): HasMany
    {
        return $this->hasMany(SupplierStockUpdate::class)->orderByDesc('id');
    }

    /**
     * The platform margin — Banij's own figure, never exposed to a
     * Client/Partner or a Partner Website (D25).
     */
    public function platformMargin(): Money
    {
        return $this->platform_rate->minus($this->supplier_rate);
    }

    public function isActive(): bool
    {
        return $this->status === OfferStatus::Active;
    }

    /**
     * What a buyer or staff should read in place of a stock figure for this
     * offer, or `null` when the real number should be shown instead
     * (§SupplyMode -- "never display fake stock figures").
     */
    public function buyerFacingAvailabilityLabel(): ?string
    {
        return $this->supply_mode->buyerFacingLabel();
    }
}
