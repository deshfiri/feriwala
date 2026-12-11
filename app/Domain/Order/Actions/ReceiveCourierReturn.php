<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;

/**
 * The parcel is back from the courier: count each line into stock or into
 * damaged stock (return to origin).
 *
 * Units go back to where the order took them from: the Partner's own stock
 * (D34), the Vendor offer's stock (D25), or the warehouse's. They left through
 * processing, so that is where they come back from; a Partner's units already
 * moved to sold (a delivery later corrected) come back from sold.
 *
 * **Once.** A parcel already received is returned as it stands, and every
 * movement carries its own idempotency key, so a double submit moves nothing
 * twice. A line can never take in more units than went out, and when some
 * units did not come back staff must say what happened to them.
 *
 * **Damaged units are charged to whoever is responsible** (D65): staff say
 * Partner or Banij. The charge is the damaged units' wholesale cost, posted
 * like any delivery charge: from the Partner's wallet (owed when it cannot
 * cover), or recorded as Banij's own loss. Every other charge stays the
 * delivery outcome's (D55) and refunds the undelivered refund's (D56).
 */
class ReceiveCourierReturn
{
    public function __construct(
        protected StockLedger $ledger,
        protected PartnerStock $partnerStock,
        protected SupplierStockLedger $supplierLedger,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected PostDeliveryCharge $charges,
        protected WholesalePriceResolver $wholesalePrices,
    ) {}

    /**
     * @param  array<string, array{restock?: int, damaged?: int}>  $counts  by line public id
     *
     * @throws ReturnRefused
     * @throws AuthorizationException
     */
    public function handle(User $actor, CourierReturn $return, array $counts, ?string $note = null, ?ChargeParty $damageResponsibility = null): CourierReturn
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Receive))) {
            throw new AuthorizationException('This account may not receive a returned parcel.');
        }

        $note = $note === null ? null : (trim($note) === '' ? null : trim($note));

        if ($damageResponsibility !== null && ! in_array($damageResponsibility, [ChargeParty::Partner, ChargeParty::Banij], true)) {
            throw ReturnRefused::courierReturnDamageResponsibilityRequired();
        }

        return $this->database->transaction(function () use ($actor, $return, $counts, $note, $damageResponsibility) {
            /** @var CourierReturn $locked */
            $locked = CourierReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->status === CourierReturnStatus::Received) {
                return $locked;
            }

            if ($locked->status !== CourierReturnStatus::WaitingForParcel) {
                throw ReturnRefused::courierReturnClosed();
            }

            $items = $locked->items()->with('orderItem.stockReservation.partnerStock', 'orderItem.stockReservation.supplierStock', 'orderItem.stockReservation.item')->get();
            $missing = false;

            foreach ($items as $item) {
                $restock = max(0, (int) ($counts[$item->public_id]['restock'] ?? 0));
                $damaged = max(0, (int) ($counts[$item->public_id]['damaged'] ?? 0));

                if ($restock + $damaged > $item->quantity_sent) {
                    throw ReturnRefused::courierReturnOverCounted($item->orderItem->sku);
                }

                $missing = $missing || $restock + $damaged < $item->quantity_sent;

                $item->forceFill(['restocked_quantity' => $restock, 'damaged_quantity' => $damaged])->save();
            }

            if ($missing && $note === null) {
                throw ReturnRefused::courierReturnNoteRequired();
            }

            $damaged = $items->contains(fn (CourierReturnItem $item) => $item->damaged_quantity > 0);

            if ($damaged && $damageResponsibility === null) {
                throw ReturnRefused::courierReturnDamageResponsibilityRequired();
            }

            foreach ($items as $item) {
                $this->move($locked, $item, StockBucket::Available, $item->restocked_quantity, $actor);
                $this->move($locked, $item, StockBucket::Damaged, $item->damaged_quantity, $actor);

                if ($item->damaged_quantity > 0 && $damageResponsibility !== null) {
                    $item->forceFill(['damage_responsibility' => $damageResponsibility->value])->save();
                    $this->chargeDamage($locked, $item, $damageResponsibility, $actor);
                }
            }

            $locked->forceFill([
                'status' => CourierReturnStatus::Received,
                'received_by' => $actor->id,
                'received_at' => CarbonImmutable::now(),
                'received_note' => $note,
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: 'order.courier_return.received',
                actorId: $actor->id,
                auditableType: CourierReturn::class,
                auditableId: $locked->id,
                before: ['status' => CourierReturnStatus::WaitingForParcel->value],
                after: [
                    'status' => CourierReturnStatus::Received->value,
                    'lines' => $items->map(fn (CourierReturnItem $item) => [
                        'sku' => $item->orderItem->sku,
                        'sent' => $item->quantity_sent,
                        'restocked' => $item->restocked_quantity,
                        'damaged' => $item->damaged_quantity,
                    ])->all(),
                    'damage_responsibility' => $damaged ? $damageResponsibility->value : null,
                ],
                note: $note,
                accountId: $locked->business_account_id,
                module: 'orders',
            ));

            return $locked;
        });
    }

    /**
     * The damaged units' wholesale cost, on whoever staff say is responsible.
     * Once per returned line, whatever arrives twice.
     */
    protected function chargeDamage(CourierReturn $return, CourierReturnItem $item, ChargeParty $party, User $actor): void
    {
        $orderItem = $item->orderItem;

        // The Partner's own units, damaged on the Partner's account: the loss is
        // already theirs in the damaged unit itself, never charged twice.
        if ($party === ChargeParty::Partner && $orderItem->stockReservation?->isPartnerSourced() === true) {
            return;
        }

        $unit = $this->unitCost($orderItem);

        if ($unit === null) {
            return;
        }

        $this->charges->handle(
            order: $return->order,
            kind: DeliveryChargeKind::ReturnDamage,
            party: $party,
            amount: $unit->multipliedBy($item->damaged_quantity),
            reason: __('cases.courier_return.receive.damage_reason', [
                'quantity' => $item->damaged_quantity,
                'product' => $orderItem->product_name,
                'reference' => $return->reference,
            ]),
            actor: $actor,
            subject: 'courier-return-item:'.$item->public_id,
        );
    }

    /** What one unit of the line costs at wholesale: frozen at placement, else today's price. */
    protected function unitCost(OrderItem $orderItem): ?Money
    {
        if ($orderItem->calculated_wholesale_unit_price !== null) {
            return $orderItem->calculated_wholesale_unit_price;
        }

        if ($orderItem->product === null) {
            return null;
        }

        return $this->wholesalePrices->calculatedUnitPrice($orderItem->product, $orderItem->variant, $orderItem->quantity);
    }

    /**
     * Take `$quantity` units of one line back into `$to`, from wherever the
     * order's reservation drew them.
     *
     * @throws ReturnRefused
     */
    protected function move(CourierReturn $return, CourierReturnItem $item, StockBucket $to, int $quantity, User $actor): void
    {
        if ($quantity < 1) {
            return;
        }

        $orderItem = $item->orderItem;
        $reservation = $orderItem->stockReservation;
        $reason = 'Back from the courier on '.$return->reference.': '.($to === StockBucket::Damaged ? 'damaged' : 'back in stock').'.';
        $key = 'courier-return-item:'.$item->public_id.':'.$to->value;

        if (! $reservation instanceof StockReservation) {
            throw ReturnRefused::courierReturnStockMissing($orderItem->sku);
        }

        $attempt = function (StockBucket $from) use ($reservation, $to, $quantity, $reason, $key, $return, $orderItem, $actor): void {
            if ($reservation->isPartnerSourced()) {
                $this->partnerStock->move(
                    $reservation->partnerStock ?? throw ReturnRefused::courierReturnStockMissing($orderItem->sku),
                    $from,
                    $to,
                    $quantity,
                    PartnerStockMovementType::ReturnReceived,
                    new MovementContext(
                        reason: $reason,
                        actorId: $actor->id,
                        sourceType: 'courier_return',
                        sourceId: $return->id,
                        idempotencyKey: $key,
                        orderItemId: $orderItem->id,
                    ),
                );

                return;
            }

            if ($reservation->isSupplierSourced()) {
                $this->supplierLedger->move(
                    $reservation->supplierStock ?? throw ReturnRefused::courierReturnStockMissing($orderItem->sku),
                    $from,
                    $to,
                    $quantity,
                    'return_received',
                    idempotencyKey: $key,
                    reason: $reason,
                );

                return;
            }

            $this->ledger->move(
                $reservation->item ?? throw ReturnRefused::courierReturnStockMissing($orderItem->sku),
                $from,
                $to,
                $quantity,
                StockMovementType::Adjustment,
                new MovementContext(
                    reason: $reason,
                    actorId: $actor->id,
                    sourceType: 'courier_return',
                    sourceId: $return->id,
                    idempotencyKey: $key,
                ),
            );
        };

        try {
            $attempt(StockBucket::Processing);
        } catch (InventoryRefused) {
            // Recorded as sold already (a delivery later corrected): it comes back from there.
            try {
                $attempt(StockBucket::Sold);
            } catch (InventoryRefused) {
                throw ReturnRefused::courierReturnStockMissing($orderItem->sku);
            }
        }
    }
}
