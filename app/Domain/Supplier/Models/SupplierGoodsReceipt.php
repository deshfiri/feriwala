<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What Banij received from a vendor for one purchase request, and how much of
 * it Banij approved (D131, release 2): the full quantity, part of it, or none.
 *
 * Written once, when Banij checks the goods, and never changed: the database
 * refuses any update or delete. Only the approved quantity earns the vendor
 * anything; a later correction is a supplier return or an adjustment.
 *
 * @property int $id
 * @property string $public_id
 * @property int $supplier_fulfilment_commitment_id
 * @property int $supplier_id
 * @property int $received_quantity
 * @property int $approved_quantity
 * @property int $rejected_quantity
 * @property string $condition good, damaged, mixed or not_received
 * @property string|null $note
 * @property int $decided_by
 * @property int|null $stock_movement_id the warehouse movement a stock order's approved units arrived by (D131)
 * @property CarbonImmutable $decided_at
 * @property-read SupplierFulfilmentCommitment $commitment
 * @property-read Supplier $supplier
 * @property-read User $decidedBy
 */
class SupplierGoodsReceipt extends Model
{
    use HasPublicId;

    public const CONDITIONS = ['good', 'damaged', 'mixed', 'not_received'];

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_quantity' => 'integer',
            'approved_quantity' => 'integer',
            'rejected_quantity' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<SupplierFulfilmentCommitment, $this>
     */
    public function commitment(): BelongsTo
    {
        return $this->belongsTo(SupplierFulfilmentCommitment::class, 'supplier_fulfilment_commitment_id');
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
