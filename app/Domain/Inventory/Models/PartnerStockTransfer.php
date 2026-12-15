<?php

namespace App\Domain\Inventory\Models;

use App\Concerns\HasPublicId;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Inventory\Actions\TransferPartnerStock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One move of a Partner's stored units from one Banij warehouse to another, by
 * staff. Append-only in the database; written only by {@see TransferPartnerStock}.
 *
 * Staff only: the Partner's own figures never change, and the Partner never
 * sees a warehouse.
 *
 * @property int $id
 * @property string $public_id
 * @property int $business_account_id
 * @property int $partner_stock_item_id
 * @property int $from_warehouse_id
 * @property int $to_warehouse_id
 * @property int $quantity
 * @property string $reason
 * @property int|null $actor_id
 * @property CarbonImmutable $created_at
 * @property-read BusinessAccount $account
 * @property-read PartnerStockItem $item
 * @property-read Warehouse $fromWarehouse
 * @property-read Warehouse $toWarehouse
 * @property-read User|null $actor
 */
class PartnerStockTransfer extends Model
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
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class, 'business_account_id');
    }

    /**
     * @return BelongsTo<PartnerStockItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PartnerStockItem::class, 'partner_stock_item_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return HasMany<PartnerStockLotMovement, $this>
     */
    public function lotMovements(): HasMany
    {
        return $this->hasMany(PartnerStockLotMovement::class);
    }
}
