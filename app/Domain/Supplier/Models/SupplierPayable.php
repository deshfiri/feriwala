<?php

namespace App\Domain\Supplier\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableEarningRule;
use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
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
 * What Banij owes one Supplier for one allocated order line (D25, P13-22).
 *
 * A claim, never money: it credits no wallet and creates nothing withdrawable.
 * The figures — Supplier, line, offer, price version, quantity, Supplier Rate,
 * gross — are locked by the database from the moment the row exists; only the
 * workflow columns move, and only through {@see HasStateMachine::transitionTo()}
 * inside the payable actions. A return appends a {@see SupplierPayableReversal}
 * rather than editing anything here.
 *
 * Confidential in the way the Supplier Rate is: never part of a Client/Partner
 * response, a Partner Website payload or a public notification.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int $supplier_id
 * @property int|null $order_id null for a stock order (D131)
 * @property int|null $order_item_id null for a stock order (D131)
 * @property int|null $order_item_allocation_id the staff allocation it was raised for
 * @property int|null $supplier_fulfilment_commitment_id the stock order it pays for (D131)
 * @property int $supplier_offer_id
 * @property int $supplier_offer_price_change_id
 * @property int $quantity
 * @property Money $supplier_rate
 * @property Money $gross_amount
 * @property string $currency_code
 * @property PayableStatus $status
 * @property string $triggering_event
 * @property PayableEarningRule $earning_rule
 * @property int|null $supplier_goods_receipt_id
 * @property string $idempotency_key
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $payment_settled_at
 * @property CarbonImmutable|null $eligible_at
 * @property CarbonImmutable|null $held_at
 * @property string|null $hold_reason
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $settled_at
 * @property string|null $settlement_reference
 * @property CarbonImmutable $created_at
 * @property-read Supplier $supplier
 * @property-read SupplierGoodsReceipt|null $goodsReceipt
 * @property-read Order|null $order
 * @property-read OrderItem|null $orderItem
 * @property-read SupplierFulfilmentCommitment|null $stockOrder
 * @property-read SupplierPurchaseInvoice|null $purchaseInvoice
 * @property-read SupplierOffer $offer
 * @property-read SupplierOfferPriceChange $priceVersion
 * @property-read PlatformFee|null $platformFee
 * @property-read DeliverySuccessFee|null $deliverySuccessFee
 * @property-read Collection<int, SupplierPayableReversal> $reversals
 * @property-read Collection<int, SupplierPayableStatusChange> $statusHistory
 */
class SupplierPayable extends Model
{
    use HasPublicId, HasReference, HasStateMachine, RecordsStatusHistory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PayableStatus::class,
            'earning_rule' => PayableEarningRule::class,
            'quantity' => 'integer',
            'supplier_rate' => MoneyCast::class,
            'gross_amount' => MoneyCast::class,
            'delivered_at' => 'immutable_datetime',
            'payment_settled_at' => 'immutable_datetime',
            'eligible_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::SupplierPayable;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * The check that earned it, on the goods-approval rule (D131).
     *
     * @return BelongsTo<SupplierGoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(SupplierGoodsReceipt::class, 'supplier_goods_receipt_id');
    }

    /**
     * The stock order it pays for, when Banij ordered stock for its own warehouse (D131).
     *
     * @return BelongsTo<SupplierFulfilmentCommitment, $this>
     */
    public function stockOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierFulfilmentCommitment::class, 'supplier_fulfilment_commitment_id');
    }

    /**
     * The purchase invoice written when Banij paid it (D131 release 4).
     *
     * @return HasOne<SupplierPurchaseInvoice, $this>
     */
    public function purchaseInvoice(): HasOne
    {
        return $this->hasOne(SupplierPurchaseInvoice::class);
    }

    /**
     * The Platform fee it was paid under (D140), kept from when Banij paid it.
     *
     * @return HasOne<PlatformFee, $this>
     */
    public function platformFee(): HasOne
    {
        return $this->hasOne(PlatformFee::class);
    }

    /**
     * The COD fee it was charged on delivery, before the Platform fee replaced it (D140).
     *
     * @return HasOne<DeliverySuccessFee, $this>
     */
    public function deliverySuccessFee(): HasOne
    {
        return $this->hasOne(DeliverySuccessFee::class);
    }

    /**
     * What the vendor supplied: the order line's own snapshot, or the offer's product for a stock order.
     *
     * @return array{product_name: string, variant_label: string|null}
     */
    public function suppliedItem(): array
    {
        if ($this->orderItem !== null) {
            return ['product_name' => $this->orderItem->product_name, 'variant_label' => $this->orderItem->variant_label];
        }

        $offer = $this->offer;

        return ['product_name' => $offer->product->name, 'variant_label' => $offer->variant?->label()];
    }

    /**
     * Paid when Banij approves the goods, rather than after delivery and payment (D131).
     */
    public function isPaidOnApproval(): bool
    {
        return $this->earning_rule === PayableEarningRule::GoodsApproval;
    }

    /**
     * The vendor order it pays for ({@see SupplierFulfilmentCommitment::findPayable()} the
     * other way round): its own for a stock order, its staff allocation's, or the line's from
     * checkout -- the one that stands, where the line had more than one.
     *
     * @return Builder<SupplierFulfilmentCommitment>
     */
    public function vendorOrder(): Builder
    {
        $query = SupplierFulfilmentCommitment::query();

        if ($this->supplier_fulfilment_commitment_id !== null) {
            return $query->whereKey($this->supplier_fulfilment_commitment_id);
        }

        if ($this->order_item_allocation_id !== null) {
            return $query->where('order_item_allocation_id', $this->order_item_allocation_id);
        }

        return $query->where('order_item_id', $this->order_item_id)
            ->whereNull('order_item_allocation_id')
            ->whereNotIn('status', [FulfilmentCommitmentStatus::Failed->value, FulfilmentCommitmentStatus::Cancelled->value])
            ->latest('id');
    }

    /**
     * Whether Banij has yet to pay it, and still may.
     */
    public function awaitsPayment(): bool
    {
        return $this->settled_at === null && $this->status->awaitsPayment();
    }

    /**
     * Whether what earns it under its own rule has happened.
     */
    public function isEarned(): bool
    {
        return $this->isPaidOnApproval()
            ? $this->supplier_goods_receipt_id !== null
            : $this->delivered_at !== null && $this->payment_settled_at !== null;
    }

    /**
     * The units Banij approved, or every unit for a payable on the old rule.
     */
    public function approvedQuantity(): int
    {
        return $this->quantity - (int) $this->reversals()->where('kind', PayableReversalKind::NotApproved->value)->sum('quantity');
    }

    /**
     * @return BelongsTo<SupplierOffer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(SupplierOffer::class, 'supplier_offer_id');
    }

    /**
     * @return BelongsTo<SupplierOfferPriceChange, $this>
     */
    public function priceVersion(): BelongsTo
    {
        return $this->belongsTo(SupplierOfferPriceChange::class, 'supplier_offer_price_change_id');
    }

    /**
     * @return HasMany<SupplierPayableReversal, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(SupplierPayableReversal::class)->orderBy('id');
    }

    /**
     * @return HasMany<SupplierPayableStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(SupplierPayableStatusChange::class)->orderBy('id');
    }

    public function reversedQuantity(): int
    {
        return (int) $this->reversals()->sum('quantity');
    }

    /**
     * What has been taken back so far, in the payable's own currency.
     */
    public function reversedAmount(): Money
    {
        return Money::fromDecimal(
            (string) ($this->reversals()->sum('amount') ?: '0'),
            $this->gross_amount->currency,
        );
    }

    /**
     * What still stands: the gross amount less every reversal. The goods alone; what the
     * vendor gets of it is after the Platform fee ({@see SupplierPayableBreakdowns}).
     */
    public function netAmount(): Money
    {
        return $this->gross_amount->minus($this->reversedAmount());
    }
}
