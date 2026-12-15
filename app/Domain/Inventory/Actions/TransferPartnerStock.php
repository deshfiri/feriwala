<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockTransfer;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Inventory\Policies\InventoryPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Move a Partner's stored units from one Banij warehouse to another (step 6 of
 * the My Products plan, approved 2026-12-14).
 *
 * Only free units move: what is held for an order, on its way, sold or back
 * from a customer stays where it is. The Partner's figures never change -- not
 * their total, not what is available -- and nothing reaches their history: a
 * warehouse is Banij's business, never shown to them.
 *
 * Under the Partner's stock-row lock, the same lock every sale and hold takes
 * first, so a storefront order cannot take the units while they move. Recorded
 * three ways in one transaction: the transfer (who, from, to, how many, why),
 * each lot's `moved_out` and `moved_in`, and the audit log.
 */
class TransferPartnerStock
{
    /** A reason shorter than this is not a reason anybody can act on later. */
    public const MINIMUM_REASON = AdjustStock::MINIMUM_REASON;

    public function __construct(
        protected DatabaseManager $database,
        protected PartnerStockCostLots $lots,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InventoryRefused when the first warehouse holds fewer free units, the
     *                          two are the same, or the second is switched off
     * @throws InvalidArgumentException when the quantity or reason is missing
     */
    public function handle(
        User $actor,
        PartnerStockItem $item,
        Warehouse $from,
        Warehouse $to,
        int $quantity,
        string $reason,
    ): PartnerStockTransfer {
        InventoryPolicy::authorize(InventoryPolicy::canEdit($actor));

        $reason = trim($reason);

        if ($quantity <= 0) {
            throw new InvalidArgumentException('A transfer moves at least one unit.');
        }

        if (mb_strlen($reason) < self::MINIMUM_REASON) {
            throw new InvalidArgumentException('A transfer needs a reason of at least '.self::MINIMUM_REASON.' characters.');
        }

        if ($from->is($to)) {
            throw InventoryRefused::sameWarehouse();
        }

        // Units may leave a switched-off warehouse -- emptying one is why they
        // move -- but never arrive in one.
        if (! $to->is_active) {
            throw InventoryRefused::warehouseInactive();
        }

        return $this->database->transaction(function () use ($actor, $item, $from, $to, $quantity, $reason) {
            /** @var PartnerStockItem $locked */
            $locked = PartnerStockItem::query()->lockForUpdate()->findOrFail($item->id);

            $transfer = PartnerStockTransfer::create([
                'business_account_id' => $locked->business_account_id,
                'partner_stock_item_id' => $locked->id,
                'from_warehouse_id' => $from->id,
                'to_warehouse_id' => $to->id,
                'quantity' => $quantity,
                'reason' => $reason,
                'actor_id' => $actor->id,
            ]);

            $this->lots->transfer($locked, $transfer);

            $this->audit->handle(new AuditEntry(
                action: 'inventory.partner_stock_transferred',
                actorId: $actor->id,
                auditableType: PartnerStockTransfer::class,
                auditableId: $transfer->id,
                after: [
                    'transfer' => $transfer->public_id,
                    'partner_stock_item' => $locked->public_id,
                    'from_warehouse' => $from->code,
                    'to_warehouse' => $to->code,
                    'quantity' => $quantity,
                ],
                reason: $reason,
                module: 'inventory',
            ));

            return $transfer;
        });
    }
}
