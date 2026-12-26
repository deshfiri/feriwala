<?php

namespace App\Domain\Supplier\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The purchase invoice Banij writes on a vendor's behalf for goods it paid for
 * (D131, release 4): what was supplied, how many units, at what rate, and the
 * wallet entry that paid it. One per paid payable, numbered from its own
 * sequence, and final in the database: never updated, never deleted.
 *
 * @property int $id
 * @property string $public_id
 * @property string $number PINV-<year>-<six digits>
 * @property int $supplier_id
 * @property int $supplier_payable_id
 * @property int|null $supplier_goods_receipt_id
 * @property int|null $supplier_fulfilment_commitment_id
 * @property int|null $order_id
 * @property string $product_name
 * @property string|null $variant_label
 * @property int $quantity
 * @property Money $unit_rate
 * @property Money $total
 * @property string $currency_code
 * @property string $settlement_reference
 * @property CarbonImmutable $issued_at
 * @property CarbonImmutable $created_at
 * @property-read Supplier $supplier
 * @property-read SupplierPayable $payable
 * @property-read SupplierGoodsReceipt|null $receipt
 * @property-read SupplierFulfilmentCommitment|null $stockOrder
 * @property-read Order|null $order
 */
class SupplierPurchaseInvoice extends Model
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
            'unit_rate' => MoneyCast::class,
            'total' => MoneyCast::class,
            'issued_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * The next number, from the invoices' own sequence: `PINV-2027-000042`.
     */
    public static function nextNumber(CarbonImmutable $at): string
    {
        $next = (int) static::query()->getConnection()->selectOne("select nextval('supplier_purchase_invoice_numbers') as n")->n;

        return sprintf('PINV-%s-%06d', $at->format('Y'), $next);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<SupplierPayable, $this>
     */
    public function payable(): BelongsTo
    {
        return $this->belongsTo(SupplierPayable::class, 'supplier_payable_id');
    }

    /**
     * @return BelongsTo<SupplierGoodsReceipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(SupplierGoodsReceipt::class, 'supplier_goods_receipt_id');
    }

    /**
     * @return BelongsTo<SupplierFulfilmentCommitment, $this>
     */
    public function stockOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierFulfilmentCommitment::class, 'supplier_fulfilment_commitment_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
