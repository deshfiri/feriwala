<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\References\ReferencePrefix;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Supplier's commitment to fulfil one order line from an on_demand or
 * pre_order offer, with no physical stock behind it (Supplier Bulk Product
 * Listing batch, correction 7).
 *
 * This row **is** the capacity reservation -- see {@see
 * \App\Domain\Supplier\Actions\RecordSupplierFulfilmentCommitment}, which
 * locks the offer and counts non-terminal commitments against its declared
 * `fulfilment_capacity` before creating one. Exactly one commitment exists
 * per {@see OrderItemAllocation} (a database-enforced 1:1), created only for
 * a non-ready-stock allocation.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int|null $order_item_allocation_id a staff allocation's; null for a line checkout gave the vendor (D131)
 * @property int|null $order_item_id null for a stock order Banij placed for its own warehouse (D131)
 * @property int|null $warehouse_id where a stock order's approved goods go
 * @property int|null $requested_by who placed a stock order
 * @property int $supplier_offer_id
 * @property int $quantity
 * @property FulfilmentCommitmentStatus $status
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $confirmation_due_at
 * @property int|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $expected_ready_at
 * @property string|null $failed_reason
 * @property CarbonImmutable|null $failed_at
 * @property int|null $cancelled_by
 * @property string|null $cancelled_reason
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $pickup_instructions what staff told the vendor about the collection (D131)
 * @property CarbonImmutable|null $handed_over_at
 * @property CarbonImmutable|null $collected_at
 * @property int|null $collected_by
 * @property CarbonImmutable|null $completed_at
 * @property-read OrderItemAllocation|null $allocation
 * @property-read OrderItem|null $orderItem
 * @property-read Warehouse|null $warehouse
 * @property-read User|null $requestedBy
 * @property-read SupplierGoodsReceipt|null $receipt
 * @property-read SupplierOffer $offer
 * @property-read User|null $confirmedBy
 * @property-read User|null $cancelledBy
 * @property-read Collection<int, SupplierFulfilmentCommitmentStatusChange> $statusHistory
 */
class SupplierFulfilmentCommitment extends Model
{
    use HasPublicId, HasReference, HasStateMachine, RecordsStatusHistory;

    protected $guarded = [];

    protected $attributes = [
        'status' => FulfilmentCommitmentStatus::AwaitingConfirmation->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FulfilmentCommitmentStatus::class,
            'quantity' => 'integer',
            'due_at' => 'immutable_datetime',
            'confirmation_due_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'expected_ready_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'handed_over_at' => 'immutable_datetime',
            'collected_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::SupplierFulfilmentCommitment;
    }

    /**
     * The vendor orders behind an order's lines, whoever gave the vendor the line:
     * checkout or staff.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeOfOrder(Builder $query, Order $order): void
    {
        $query->whereHas('orderItem', fn (Builder $item) => $item->where('order_id', $order->id));
    }

    /**
     * Those whose goods are still the vendor's to prepare ({@see withVendorStatuses()}).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithVendor(Builder $query): void
    {
        $query->whereIn('status', self::withVendorStatuses());
    }

    /**
     * Those still with the vendor, that nobody needs any more: the order ended, a change
     * replaced its line, or the line was given to another source ({@see isNeeded()}).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeLeftOver(Builder $query): void
    {
        $query->whereIn('status', self::withVendorStatuses())
            ->whereNotNull('order_item_id')
            ->where(fn (Builder $left) => $left
                ->whereHas('orderItem', fn (Builder $item) => $item
                    ->whereNotNull('superseded_by_revision_id')
                    ->orWhereHas('order', fn (Builder $order) => $order->where('stage', OrderStage::Cancelled->value)))
                ->orWhereHas('allocation', fn (Builder $allocation) => $allocation->where('status', '<>', AllocationStatus::Active->value)));
    }

    /**
     * Lock an order's vendor orders, before the order itself: whatever moves one of them
     * locks it first and its order after, so the two wait for each other and never cross.
     * Within the caller's transaction.
     */
    public static function lockOfOrder(Order $order): void
    {
        static::query()->ofOrder($order)->orderBy('id')->lockForUpdate()->get('id');
    }

    /**
     * The vendor order checkout made for a line, whatever became of it: the latest, as a
     * payment put on hold may have made the vendor a new one.
     */
    public static function fromCheckout(OrderItem $item): ?self
    {
        return static::query()
            ->where('order_item_id', $item->id)
            ->whereNull('order_item_allocation_id')
            ->latest('id')
            ->first();
    }

    /**
     * The set of statuses that still hold capacity against the offer's
     * `fulfilment_capacity` -- every state before the commitment reaches a
     * terminal one.
     *
     * @return list<FulfilmentCommitmentStatus>
     */
    public static function nonTerminalStatuses(): array
    {
        return array_values(array_filter(
            FulfilmentCommitmentStatus::cases(),
            fn (FulfilmentCommitmentStatus $status) => ! $status->isTerminal(),
        ));
    }

    /**
     * The statuses in which the goods are still the vendor's to prepare: given to it, and
     * not yet handed over.
     *
     * @return list<FulfilmentCommitmentStatus>
     */
    public static function withVendorStatuses(): array
    {
        return array_values(array_filter(
            self::nonTerminalStatuses(),
            fn (FulfilmentCommitmentStatus $status) => ! $status->isHandedOver(),
        ));
    }

    /**
     * The statuses that still take an offer's fulfilment capacity (D131):
     * not yet ready to leave the vendor.
     *
     * @return list<FulfilmentCommitmentStatus>
     */
    public static function capacityStatuses(): array
    {
        return array_values(array_filter(
            FulfilmentCommitmentStatus::cases(),
            fn (FulfilmentCommitmentStatus $status) => $status->holdsCapacity(),
        ));
    }

    /**
     * @return BelongsTo<OrderItemAllocation, $this>
     */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(OrderItemAllocation::class, 'order_item_allocation_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * A stock order's payable (D131); an order line's payable hangs off its line or allocation.
     *
     * @return HasOne<SupplierPayable, $this>
     */
    public function stockOrderPayable(): HasOne
    {
        return $this->hasOne(SupplierPayable::class, 'supplier_fulfilment_commitment_id');
    }

    /**
     * The payable that pays for this order: its own for a stock order, or the one its
     * order line's staff allocation, or the line itself, was given.
     */
    public function findPayable(): ?SupplierPayable
    {
        if ($this->isStockOrder()) {
            return $this->stockOrderPayable;
        }

        if ($this->order_item_allocation_id !== null) {
            return SupplierPayable::query()->where('order_item_allocation_id', $this->order_item_allocation_id)->first();
        }

        return SupplierPayable::query()
            ->where('order_item_id', $this->order_item_id)
            ->whereNull('order_item_allocation_id')
            ->latest('id')
            ->first();
    }

    /**
     * What the vendor supplies, as the vendor sees it: the order line's own
     * snapshot, or the offer's product for a stock order, and the rate agreed
     * (a staff allocation's, the price version checkout took, or the stock
     * order's). Never the customer, Banij's price or its margin.
     *
     * @return array{product_name: string, sku: string, variant: string|null, order_reference: string|null, rate: Money|null}
     */
    public function suppliedItem(): array
    {
        $item = $this->orderItem;

        if ($item !== null) {
            return [
                'product_name' => $item->product_name,
                'sku' => $item->sku,
                'variant' => $item->variant_label,
                'order_reference' => $item->order->reference,
                'rate' => $this->allocation !== null ? $this->allocation->unit_cost : $item->supplier_rate,
            ];
        }

        $offer = $this->offer;

        return [
            'product_name' => $offer->product->name,
            'sku' => $offer->variant !== null ? $offer->variant->sku : $offer->product->sku,
            'variant' => $offer->variant?->label(),
            'order_reference' => null,
            'rate' => $this->stockOrderPayable?->supplier_rate,
        ];
    }

    /**
     * Banij ordering stock for its own warehouse, with no customer order behind it (D131).
     */
    public function isStockOrder(): bool
    {
        return $this->order_item_id === null;
    }

    /**
     * Whether the goods are still needed for what they were ordered for: the order did not
     * end, no change replaced its line, and the line was not given to another source. Banij's
     * own stock order is needed until somebody cancels it.
     */
    public function isNeeded(): bool
    {
        $item = $this->orderItem;

        return $item === null
            || ($item->superseded_by_revision_id === null
                && OrderStage::of($item->order) !== OrderStage::Cancelled
                && ($this->allocation === null || $this->allocation->status === AllocationStatus::Active));
    }

    /** The goods are still the vendor's to prepare. */
    public function isWithVendor(): bool
    {
        return in_array($this->status, self::withVendorStatuses(), true);
    }

    /** The goods left the vendor, and Banij has yet to say how many it takes. */
    public function goodsAreBeingChecked(): bool
    {
        return in_array($this->status, [FulfilmentCommitmentStatus::HandedOver, FulfilmentCommitmentStatus::UnderVerification], true);
    }

    /** The vendor itself turned it down, as opposed to Banij cancelling it. */
    public function wasDeclined(): bool
    {
        return $this->status === FulfilmentCommitmentStatus::Cancelled
            && $this->statusHistory->last()?->source === SupplierStatusChangeSource::Supplier;
    }

    /** The vendor is to send the goods, or Banij is still to check them: whether they come is not known yet. */
    public function isStillToCome(): bool
    {
        return $this->isWithVendor() || $this->goodsAreBeingChecked();
    }

    /**
     * What Banij received and approved, once it checked the goods (D131).
     *
     * @return HasOne<SupplierGoodsReceipt, $this>
     */
    public function receipt(): HasOne
    {
        return $this->hasOne(SupplierGoodsReceipt::class);
    }

    /**
     * @return BelongsTo<SupplierOffer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(SupplierOffer::class, 'supplier_offer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return HasMany<SupplierFulfilmentCommitmentStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(SupplierFulfilmentCommitmentStatusChange::class)->orderBy('id');
    }

    /**
     * Whether this commitment is one of the given Supplier's own — the whole
     * of the Supplier self-service workspace's scoping (Advanced Order
     * Management batch, Commit 2). Read from the offer rather than a direct
     * column, since that is the one place `supplier_id` already lives.
     */
    public function belongsToSupplier(Supplier $supplier): bool
    {
        return $this->offer->supplier_id === $supplier->id;
    }
}
