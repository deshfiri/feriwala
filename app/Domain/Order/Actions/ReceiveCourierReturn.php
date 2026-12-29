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
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use InvalidArgumentException;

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
 * **What Banij bought from a vendor is Banij's** (D131): it arrives in Banij's own
 * warehouse, never in the vendor's stock, and the vendor keeps its pay
 * ({@see takeInBought()}).
 *
 * **Units already back are never added again.** An order cancelled before its
 * parcel was closed with it (2026-12-17) had its units put back on sale and left
 * the parcel waiting here. Received, it is closed as it would be now, and nothing
 * moves: whoever received it corrects the count if a unit is damaged or missing.
 * Where only some lines are back, or the order goes on, the rest is received as
 * ever and those lines are left out of the count ({@see leavesOut()}).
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
    public function handle(User $actor, CourierReturn $return, array $counts, ?string $note = null, ?ChargeParty $damageResponsibility = null, ?ChargeResponsibility $returnChargeResponsibility = null): CourierReturn
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Receive))) {
            throw new AuthorizationException('This account may not receive a returned parcel.');
        }

        $note = $note === null ? null : (trim($note) === '' ? null : trim($note));

        if ($damageResponsibility !== null && ! in_array($damageResponsibility, [ChargeParty::Partner, ChargeParty::Banij], true)) {
            throw ReturnRefused::courierReturnDamageResponsibilityRequired();
        }

        return $this->database->transaction(function () use ($actor, $return, $counts, $note, $damageResponsibility, $returnChargeResponsibility) {
            // The order first, as recording what was kept does (D74): the two never wait
            // for each other.
            $order = Order::query()->whereKey($return->order_id)->lockForUpdate()->firstOrFail();

            /** @var CourierReturn $locked */
            $locked = CourierReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->status === CourierReturnStatus::Received) {
                return $locked;
            }

            if ($locked->status !== CourierReturnStatus::WaitingForParcel) {
                throw ReturnRefused::courierReturnClosed();
            }

            $this->takenFromParts = [];
            $items = $locked->items()->with('orderItem.stockReservation.partnerStock', 'orderItem.stockReservation.supplierStock', 'orderItem.stockReservation.item')->get();
            $back = $items->filter(fn (CourierReturnItem $item) => BoughtVendorGoods::nothingIsOut($item->orderItem));

            if ($order->cancelled_at !== null && $items->isNotEmpty() && $back->count() === $items->count()) {
                return $this->close($locked, $actor, $note);
            }

            $missing = false;

            foreach ($items->diff($back) as $item) {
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

            foreach ($items->diff($back) as $item) {
                $this->takeIn($locked, $item, $actor);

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

            $this->confirmReturn($actor, $locked, $returnChargeResponsibility);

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
                        ...($back->contains($item) ? ['already_back' => true] : []),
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

    /** Whether some of its units are in stock again already, so receiving it adds only the rest. */
    public static function leavesOut(CourierReturn $return): bool
    {
        return $return->items()->with('orderItem.stockReservation')->get()
            ->contains(fn (CourierReturnItem $item) => $item->restocked_quantity + $item->damaged_quantity === 0
                && BoughtVendorGoods::nothingIsOut($item->orderItem));
    }

    /** Nothing in it is still out: its order was cancelled and the units are on sale again. */
    protected function close(CourierReturn $return, User $actor, ?string $note): CourierReturn
    {
        $return->forceFill([
            'status' => CourierReturnStatus::Cancelled,
            'cancelled_at' => CarbonImmutable::now(),
            'cancel_reason' => CourierReturn::CANCELLED_WITH_ORDER,
        ])->save();

        $this->audit->handle(new AuditEntry(
            action: 'order.courier_return.closed',
            actorId: $actor->id,
            auditableType: CourierReturn::class,
            auditableId: $return->id,
            before: ['status' => CourierReturnStatus::WaitingForParcel->value],
            after: ['status' => CourierReturnStatus::Cancelled->value, 'cancel_reason' => CourierReturn::CANCELLED_WITH_ORDER],
            note: $note,
            accountId: $return->business_account_id,
            module: 'orders',
        ));

        return $return;
    }

    /**
     * The parcel is back, so the order's delivery outcome says so (D55, amended
     * 2026-12-14): a failed delivery waits for its return, and receiving it here
     * is that return confirmed — which is when the courier's return charge is
     * due. It falls to whoever was chosen when the delivery failed, else to the
     * one chosen here. A shared split stays for staff to settle on the order.
     *
     * @throws ReturnRefused when a return charge is due and nobody bears it yet
     */
    protected function confirmReturn(User $actor, CourierReturn $return, ?ChargeResponsibility $chosen): void
    {
        $order = $return->order()->firstOrFail();
        $latest = OrderDeliveryOutcome::query()->where('order_id', $order->id)->orderByDesc('revision')->first();

        if ($latest === null
            || $latest->return_status !== ReturnProgress::Pending
            || ! $latest->outcome->isUndelivered()
            || $latest->responsibility === ChargeResponsibility::Shared
            // Sent again, then partly delivered and not counted (D74): the outcome on record
            // is the earlier attempt's. The count, once recorded, finds the parcel back.
            || ($latest->outcome !== DeliveryOutcome::PartiallyDelivered && OrderDeliveryOutcome::awaitsCount($order))) {
            return;
        }

        $kept = [];

        if ($latest->kept_quantities !== null) {
            $publicIds = $order->items()->pluck('public_id', 'id');

            foreach ($latest->kept_quantities as $itemId => $quantity) {
                $kept[(string) $publicIds[$itemId]] = (int) $quantity;
            }
        }

        try {
            app(RecordDeliveryOutcome::class)->handle($actor, $order, new DeliveryOutcomeSubmission(
                outcome: $latest->outcome === DeliveryOutcome::ReturnInProgress ? DeliveryOutcome::Returned : $latest->outcome,
                collectedCod: $latest->collected_cod_amount,
                adjustmentReason: $latest->adjustment_reason,
                deliveryChargeCollected: $latest->delivery_charge_collected,
                productAcceptance: $latest->product_acceptance,
                returnStatus: ReturnProgress::Confirmed,
                responsibility: $latest->responsibility ?? $chosen,
                courierReference: $latest->courier_reference,
                remarks: __('delivery_outcome.reason.return_received', ['reference' => $return->reference]),
                keptQuantities: $kept,
            ));
        } catch (InvalidArgumentException $refused) {
            throw new ReturnRefused(422, 'return_charge_responsibility_required', $refused->getMessage());
        }
    }

    /** @var array<int, int> units already counted back into each part pick, by hold, for the parcel being received */
    protected array $takenFromParts = [];

    /**
     * Back into the warehouses the line's part picks drew on, each up to what it
     * sent, oldest first: good units, then damaged ones, never more than a part held.
     *
     * @param  Collection<int, StockReservation>  $parts
     *
     * @throws ReturnRefused
     */
    protected function backToParts(Collection $parts, CourierReturnItem $item, StockBucket $to, int $quantity, string $reason, string $key, CourierReturn $return, User $actor): void
    {
        $left = $quantity;

        foreach ($parts as $hold) {
            $room = $hold->quantity - ($this->takenFromParts[$hold->id] ?? 0);
            $units = min($left, $room);

            if ($units < 1) {
                continue;
            }

            try {
                $this->ledger->move($hold->item ?? throw ReturnRefused::courierReturnStockMissing($item->orderItem->sku), StockBucket::Processing, $to, $units, StockMovementType::Adjustment, new MovementContext(
                    reason: $reason,
                    actorId: $actor->id,
                    sourceType: 'courier_return',
                    sourceId: $return->id,
                    idempotencyKey: $key.':'.$hold->id,
                ));
            } catch (InventoryRefused) {
                throw ReturnRefused::courierReturnStockMissing($item->orderItem->sku);
            }

            $this->takenFromParts[$hold->id] = ($this->takenFromParts[$hold->id] ?? 0) + $units;
            $left -= $units;
        }

        if ($left > 0) {
            throw ReturnRefused::courierReturnStockMissing($item->orderItem->sku);
        }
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
     * One line's counted units go where they belong: those Banij bought from a vendor into
     * Banij's warehouse, the rest to where the order took them from.
     *
     * The count does not say which units are whose. Units from a warehouse are counted
     * first: they have to leave processing, while a bought one nobody counted is in no stock.
     *
     * @throws ReturnRefused
     */
    protected function takeIn(CourierReturn $return, CourierReturnItem $item, User $actor): void
    {
        $vendorOrders = BoughtVendorGoods::withParcel($item->orderItem);

        if ($vendorOrders->isEmpty()) {
            $this->move($return, $item, StockBucket::Available, $item->restocked_quantity, $actor);
            $this->move($return, $item, StockBucket::Damaged, $item->damaged_quantity, $actor);

            return;
        }

        $supplied = BoughtVendorGoods::unitsWithParcel($item->orderItem);
        $bought = min($item->quantity_sent, $supplied);
        $good = min($item->restocked_quantity, $item->quantity_sent - $bought);
        $damaged = min($item->damaged_quantity, $item->quantity_sent - $bought - $good);

        $this->move($return, $item, StockBucket::Available, $good, $actor);
        $this->move($return, $item, StockBucket::Damaged, $damaged, $actor);

        // Banij's own units were set aside for the line as well, and the vendor's went out in
        // their place: whatever became of those, kept by the customer too, these never left the shelf.
        if (BoughtVendorGoods::banijHoldStands($item->orderItem)) {
            $this->move($return, $item, StockBucket::Available, $supplied, $actor, neverLeft: true);
        }

        $this->takeInBought($vendorOrders, $return, $item, $item->restocked_quantity - $good, $item->damaged_quantity - $damaged, $actor);
    }

    /**
     * Goods Banij bought were in no warehouse before, so they arrive in Banij's default one
     * rather than leave processing: good units first, then damaged ones, never more of a
     * vendor order than Banij approved.
     *
     * @param  Collection<int, SupplierFulfilmentCommitment>  $vendorOrders
     *
     * @throws ReturnRefused
     */
    protected function takeInBought(Collection $vendorOrders, CourierReturn $return, CourierReturnItem $item, int $good, int $damaged, User $actor): void
    {
        $left = [StockBucket::Available->value => $good, StockBucket::Damaged->value => $damaged];

        foreach ($vendorOrders as $vendorOrder) {
            $room = $vendorOrder->receipt->approved_quantity ?? 0;

            foreach ([StockBucket::Available, StockBucket::Damaged] as $to) {
                $units = min($left[$to->value], $room);

                if ($units < 1) {
                    continue;
                }

                $this->ledger->move(
                    KeepApprovedGoods::stockFor($vendorOrder) ?? throw ReturnRefused::courierReturnStockMissing($item->orderItem->sku),
                    null,
                    $to,
                    $units,
                    StockMovementType::Adjustment,
                    new MovementContext(
                        reason: 'Bought from the vendor on '.$vendorOrder->reference.', back from the courier on '.$return->reference.': '.($to === StockBucket::Damaged ? 'damaged' : 'back in stock').'.',
                        actorId: $actor->id,
                        sourceType: 'courier_return',
                        sourceId: $return->id,
                        idempotencyKey: 'courier-return-item:'.$item->public_id.':'.$to->value.':bought:'.$vendorOrder->public_id,
                    ),
                );

                $left[$to->value] -= $units;
                $room -= $units;
            }
        }

        if (array_sum($left) > 0) {
            throw ReturnRefused::courierReturnStockMissing($item->orderItem->sku);
        }
    }

    /**
     * Take `$quantity` units of one line back into `$to`, from wherever the
     * order's reservation drew them.
     *
     * @param  bool  $neverLeft  set aside for the line, but a vendor's went out in their place
     *
     * @throws ReturnRefused
     */
    protected function move(CourierReturn $return, CourierReturnItem $item, StockBucket $to, int $quantity, User $actor, bool $neverLeft = false): void
    {
        if ($quantity < 1) {
            return;
        }

        $orderItem = $item->orderItem;
        $reservation = OrderLineReservation::current($orderItem);
        $reason = $neverLeft
            ? 'Set aside for an order a vendor supplied, and back on sale with its parcel '.$return->reference.'.'
            : 'Back from the courier on '.$return->reference.': '.($to === StockBucket::Damaged ? 'damaged' : 'back in stock').'.';
        $key = 'courier-return-item:'.$item->public_id.':'.($neverLeft ? 'never-left' : $to->value);
        $parts = OrderLineReservation::partPicks($orderItem);

        // Parts picked from warehouses carried the line out: each takes back what it sent.
        if ($parts->isNotEmpty()) {
            $this->backToParts($parts, $item, $to, $quantity, $reason, $key, $return, $actor);

            return;
        }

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
