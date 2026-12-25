<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Models\User;
use App\Support\References\ReferencePrefix;
use Carbon\CarbonImmutable;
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
 * @property int $order_item_id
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
 * @property-read OrderItem $orderItem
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
