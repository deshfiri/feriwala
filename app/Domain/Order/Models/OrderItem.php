<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * One line of an order: what was bought, as it was named and priced then (P6-1).
 *
 * A snapshot. The product may be renamed, repriced or withdrawn tomorrow; this
 * line goes on saying what was sold, at what price, with what discount and tax.
 * Written once, with the order, and never changed or removed — here and in the
 * database. A correction never edits it either (D38): an applied
 * {@see OrderRevision} marks it superseded, once, and writes the corrected line
 * as a new row that names the revision which introduced it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $line_number
 * @property int|null $product_id
 * @property array<string, mixed>|null $product_id_snapshot
 * @property array<string, mixed>|null $product_variant_id_snapshot
 * @property int|null $product_variant_id
 * @property string $sku
 * @property string $product_name
 * @property string|null $variant_label
 * @property int $quantity
 * @property string $currency_code
 * @property Money $unit_price
 * @property Money $line_subtotal
 * @property Money $discount
 * @property Money $tax
 * @property Money $tax_included
 * @property Money $line_total
 * @property Money|null $resale_amount a Non-Conditional account's declared resale/COD amount for this line
 * @property Money|null $product_cost what Banij is owed for a line filled from central stock for an account that never bought it
 * @property Money|null $calculated_wholesale_unit_price the calculated wholesale price per unit, frozen at placement: what a Storefront profit is settled on
 * @property Money|null $platform_retained_amount the suggested selling price times the quantity, frozen at placement: what the platform keeps from that line, and the base the partner's profit is measured from
 * @property Money|null $suggested_unit_price the platform's suggested selling price per unit when the line was placed, frozen with it: what a damaged unit of it is worth at most (D35)
 * @property string|null $tax_code
 * @property int|null $tax_rate_basis_points
 * @property string|null $tax_mode
 * @property int|null $stock_reservation_id
 * @property int|null $supplier_id
 * @property int|null $supplier_offer_id
 * @property int|null $supplier_offer_price_change_id
 * @property Money|null $supplier_rate
 * @property Money|null $platform_rate
 * @property Money|null $platform_margin
 * @property string|null $supplier_currency_code
 * @property int|null $supplier_allocated_quantity
 * @property CarbonImmutable|null $supplier_allocated_at
 * @property int|null $sourcing_group_id legacy: set only on lines written while sourcing groups drove allocation; never written now
 * @property int|null $sourcing_canonical_product_id legacy, see above
 * @property int|null $sourcing_canonical_variant_id legacy, see above
 * @property int|null $superseded_by_revision_id the applied revision that replaced or removed this line (D38); null while it is part of the order
 * @property int|null $introduced_by_revision_id the applied revision that wrote this line (D38); null for a line written at placement
 * @property CarbonImmutable|null $created_at
 * @property-read Order $order
 * @property-read OrderRevision|null $supersededBy
 * @property-read OrderRevision|null $introducedBy
 * @property-read Product|null $product
 * @property-read ProductVariant|null $variant
 * @property-read StockReservation|null $stockReservation
 * @property-read Supplier|null $supplier
 * @property-read SupplierOffer|null $supplierOffer
 * @property-read SupplierPayable|null $supplierPayable
 * @property-read OrderItemAllocation|null $activeAllocation
 *
 * A Supplier-backed line also snapshots, once and immutably, the Supplier, the
 * exact offer and price version it was allocated at, both rates and the margin
 * (D25, P13-21). Those columns are Banij's own: never part of a Client,
 * Partner or Storefront payload — {@see isSupplierBacked()}.
 */
class OrderItem extends Model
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
            'quantity' => 'integer',
            'line_number' => 'integer',
            'product_id_snapshot' => 'array',
            'product_variant_id_snapshot' => 'array',
            'unit_price' => MoneyCast::class,
            'line_subtotal' => MoneyCast::class,
            'discount' => MoneyCast::class,
            'tax' => MoneyCast::class,
            'tax_included' => MoneyCast::class,
            'line_total' => MoneyCast::class,
            'resale_amount' => MoneyCast::class,
            'product_cost' => MoneyCast::class,
            'calculated_wholesale_unit_price' => MoneyCast::class,
            'platform_retained_amount' => MoneyCast::class,
            'suggested_unit_price' => MoneyCast::class,
            'tax_rate_basis_points' => 'integer',
            'supplier_rate' => MoneyCast::class.':supplier_currency_code',
            'platform_rate' => MoneyCast::class.':supplier_currency_code',
            'platform_margin' => MoneyCast::class.':supplier_currency_code',
            'supplier_allocated_quantity' => 'integer',
            'supplier_allocated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether this line's product cost was left to be recovered from the
     * proceeds of the sale: a Non-Conditional wholesale line, or a storefront
     * line filled from central stock for an account that never bought it.
     */
    public function defersProductCost(): bool
    {
        // An exchange line (D35) replaces goods that were already sold: nothing is
        // recovered from it, and no second profit follows from it.
        if ($this->order->isExchange()) {
            return false;
        }

        // A wholesale order paid in full (D34) bought its goods outright, whatever
        // the account's type: there is no COD amount to recover them from.
        return $this->platform_retained_amount !== null
            || $this->product_cost !== null
            || ($this->order->isNonConditional() && ! $this->order->usesFullPaymentModel());
    }

    /**
     * What is recovered from this line's proceeds before the reseller earns.
     *
     * A storefront line filled from central stock for an account that never
     * bought it keeps the platform's suggested selling price, snapshotted when
     * the order was placed: the partner's profit is what the store sold it for
     * above that, and never depends on the product's base cost. The tax
     * collected on the line is never the partner's either, so it is kept too.
     * A line placed before that snapshot existed keeps the product cost it
     * snapshotted; a wholesale line keeps its whole total.
     */
    public function recoverableAmount(): Money
    {
        // Paid for in full at checkout: nothing is recovered from the proceeds.
        if ($this->order->productCostWasPaid()) {
            return Money::zero($this->line_total->currency);
        }

        $kept = $this->platform_retained_amount ?? $this->product_cost;

        return $kept === null
            ? $this->line_total
            : $kept->plus($this->tax)->plus($this->tax_included);
    }

    /**
     * Whether this line was allocated to one Supplier's offer (D25, P13-21).
     */
    public function isSupplierBacked(): bool
    {
        return $this->supplier_offer_id !== null;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<SupplierOffer, $this>
     */
    public function supplierOffer(): BelongsTo
    {
        return $this->belongsTo(SupplierOffer::class);
    }

    /**
     * @return HasOne<SupplierPayable, $this>
     */
    public function supplierPayable(): HasOne
    {
        return $this->hasOne(SupplierPayable::class);
    }

    /**
     * This line's reseller-earning settlement, for a Non-Conditional order
     * (D-new). Null until `Delivered` is reached at least once.
     *
     * @return HasOne<OrderProceedsSettlement, $this>
     */
    public function proceedsSettlement(): HasOne
    {
        return $this->hasOne(OrderProceedsSettlement::class);
    }

    /**
     * The staff-chosen source currently holding this line, if any
     * ({@see AllocateOrderLineSource}) — separate
     * from the columns above, which snapshot what a Partner Selling/wholesale
     * line was allocated to at placement time and are never rewritten.
     *
     * Only ever the line's single source before split allocation
     * (Advanced Order Management batch, Commit 3); {@see activeAllocations()}
     * is the one to use now that a line may hold more than one at once —
     * kept rather than removed since a non-split line's "the one source" is
     * still a meaningful question, and several existing call sites ask it.
     *
     * @return HasOne<OrderItemAllocation, $this>
     */
    public function activeAllocation(): HasOne
    {
        return $this->hasOne(OrderItemAllocation::class)->where('status', AllocationStatus::Active);
    }

    /**
     * Every source currently holding part of this line — one row when the
     * line is not split, several when it is.
     *
     * @return HasMany<OrderItemAllocation, $this>
     */
    public function activeAllocations(): HasMany
    {
        return $this->hasMany(OrderItemAllocation::class)->where('status', AllocationStatus::Active);
    }

    protected static function booted(): void
    {
        static::updating(function (OrderItem $item): void {
            // An exchange line has no stock held until the returned goods are
            // approved, so its empty reservation may be filled.
            $fillsExchangeReservation = array_keys($item->getDirty()) === ['stock_reservation_id']
                && $item->getOriginal('stock_reservation_id') === null
                && $item->order()->value('source') === OrderSource::Exchange;

            // An applied revision supersedes the line, once (D38). The database
            // checks that the revision is applied, is this order's and names the line.
            $supersededByRevision = array_keys($item->getDirty()) === ['superseded_by_revision_id']
                && $item->getOriginal('superseded_by_revision_id') === null;

            if (! $fillsExchangeReservation && ! $supersededByRevision) {
                throw new LogicException('An order line is a snapshot of what was bought and cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('An order line is a snapshot of what was bought and cannot be removed.'));
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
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
     * Whether a stock reservation was taken for this very line: when the order was
     * placed (`…-L2`), by the staff edit that put the line on it (`…-R1-L2`), in
     * the warehouse staff picked for it (`…-L2-S1`), or again after the first ended
     * (`…-L2-R1`).
     */
    public function tookReservation(StockReservation $reservation, Order $order): bool
    {
        return preg_match('/^'.preg_quote($order->reference, '/').'(-R\\d+)?-L'.$this->line_number.'(-[RS]\\d+)?$/', $reservation->reference) === 1
            && $reservation->quantity === $this->quantity;
    }

    /**
     * @return BelongsTo<StockReservation, $this>
     */
    public function stockReservation(): BelongsTo
    {
        return $this->belongsTo(StockReservation::class);
    }

    /**
     * @return BelongsTo<OrderRevision, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(OrderRevision::class, 'superseded_by_revision_id');
    }

    /**
     * @return BelongsTo<OrderRevision, $this>
     */
    public function introducedBy(): BelongsTo
    {
        return $this->belongsTo(OrderRevision::class, 'introduced_by_revision_id');
    }

    /** Whether this line is still part of the order (D38). */
    public function isEffective(): bool
    {
        return $this->superseded_by_revision_id === null;
    }
}
