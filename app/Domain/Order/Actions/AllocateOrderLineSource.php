<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Data\AllocationCandidate;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Policies\OrderPolicy;
use App\Domain\Order\Queries\AllocationSourceCandidates;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\AccrueSupplierPayable;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Actions\RecordSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Exceptions\FulfilmentCapacityExhausted;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Assign one order line to the source a member of staff chose, and everything
 * that follows from it.
 *
 * **The platform does not choose.** {@see AllocationSourceCandidates} reports
 * what every source holds and what it would earn; this takes the one a person
 * picked and commits to it. Nothing here falls back to the cheapest Supplier,
 * and a source that has become unavailable since the panel was rendered is
 * refused rather than quietly swapped — the reason goes back to the staff
 * member so they can choose again from a refreshed list.
 *
 * **Split allocation** (Advanced Order Management batch, Commit 3): a line
 * may hold more than one simultaneously active allocation at once, each for
 * part of its quantity — different units from different sources, not a
 * second claim on the same units. `$quantity` defaults to whatever is not
 * yet covered by any active allocation, so every call that omits it keeps
 * behaving exactly as the single-source original did. `$replacingAllocationId`
 * names the one specific existing allocation being handed to a new source;
 * omitted, a call either re-confirms an already-active exact source
 * (unchanged, idempotent) or adds a brand-new split for still-unallocated
 * units — never implicitly replaces anything.
 *
 * ### What one allocation does, atomically
 *
 * Under a per-line distributed lock and inside one transaction: the line is
 * locked, the chosen source re-checked against live availability, the
 * reservation taken, the decision written as an {@see OrderItemAllocation}
 * snapshot, and — for a Supplier source only — the pending payable raised. A
 * Central Warehouse line never creates a Supplier payable.
 *
 * ### Reallocation
 *
 * Moving a line to a different source releases the previous reservation,
 * cancels the previous pending payable, marks the old allocation superseded and
 * points it at its replacement, then allocates the new source — all in the same
 * transaction. There is never a moment with two active reservations or two live
 * payables for one line, and the database refuses it independently: a partial
 * unique index allows one `active` allocation per line, and one live payable
 * per line.
 *
 * A Vendor that still has the line is told it is not needed any more; goods Banij bought
 * from it stay bought, and go into Banij's stock ({@see WithdrawSupplierCommitment}).
 *
 * ### What it refuses ({@see blocker()}, 2026-12-29)
 *
 * A line whose order has ended: nobody would get the goods. That includes one whose parcel
 * the courier cancelled, as another can never be booked for it. A line that checkout gave
 * to a Vendor who is still to send it, as it would then come from both; staff cancel the
 * Vendor's order first. And one whose Vendor's goods are being checked, until they are.
 *
 * ### The line's own hold
 *
 * A wholesale line usually has Banij's stock set aside for it already, in the
 * warehouse checkout found first. Picking a Banij warehouse for the whole line
 * moves that hold there: the first is given back and the units are set aside in
 * the picked warehouse, for as long, and committed if the first was. So the line
 * never holds its units twice, and what is sold is counted where it leaves from
 * (found 2026-12-17: the pick took a second hold, in any warehouse, and payment
 * still sold the units of the first). A line nothing is held for any more, or
 * never was, is held there the same way, so the pick does not lapse on an order
 * that needs it. Once a courier is booked or it is packed, its hold moves only by
 * the override. A source for part of a line, or a Vendor's, leaves the line's own
 * hold as it is.
 *
 * Idempotent. Re-confirming the source a line already holds returns the
 * existing allocation and touches nothing, so a double-clicked confirmation or
 * a retried request cannot reserve twice or owe twice.
 */
class AllocateOrderLineSource
{
    public function __construct(
        protected AllocationSourceCandidates $candidates,
        protected StockReservations $reservations,
        protected AccrueSupplierPayable $payables,
        protected CancelSupplierPayable $cancellations,
        protected RecordSupplierFulfilmentCommitment $commitments,
        protected WithdrawSupplierCommitment $vendorOrders,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected GiveBackOrderStock $stock,
    ) {}

    /**
     * @param  string  $sourceId  a warehouse's or Supplier offer's **public** id
     * @param  bool  $override  force a reallocation past picking/dispatch — only
     *                          ever true when the caller has already checked
     *                          {@see OrderPolicy::overrideFulfilmentState()}
     * @param  int|null  $quantity  how much of the line this allocation should
     *                              cover; defaults to everything not yet covered
     *                              by another active allocation
     * @param  string|null  $replacingAllocationId  the specific existing active
     *                                              allocation's public id being
     *                                              handed to this source, when
     *                                              this is a reallocation rather
     *                                              than a new split
     *
     * @throws AllocationRefused
     */
    public function handle(
        OrderItem $line,
        AllocationSourceType $sourceType,
        string $sourceId,
        User $actor,
        string $reason,
        bool $override = false,
        ?int $quantity = null,
        ?string $replacingAllocationId = null,
    ): OrderItemAllocation {
        if (trim($reason) === '') {
            throw AllocationRefused::because('A reason is required and is recorded against this allocation.');
        }

        return $this->lock->run(
            key: 'order-line:allocate:'.$line->id,
            callback: fn () => $this->allocate($line, $sourceType, $sourceId, $actor, trim($reason), $override, $quantity, $replacingAllocationId),
            ttlSeconds: 30,
            waitSeconds: 10,
        );
    }

    /**
     * Why no source at all may be chosen for the line now, in the reader's language, or null
     * when one may be. The order page offers none then.
     */
    public static function blocker(Order $order, OrderItem $line): ?string
    {
        if ($order->stage === OrderStage::Cancelled) {
            return __('orders.admin.refused.order_ended');
        }

        $vendorOrder = $line->isSupplierBacked() ? SupplierFulfilmentCommitment::fromCheckout($line) : null;

        if ($vendorOrder === null || ! $vendorOrder->isStillToCome()) {
            return null;
        }

        return __($vendorOrder->goodsAreBeingChecked() ? 'orders.admin.refused.vendor_goods_being_checked' : 'orders.admin.refused.vendor_has_line');
    }

    /**
     * @throws AllocationRefused
     */
    protected function allocate(
        OrderItem $line,
        AllocationSourceType $sourceType,
        string $sourceId,
        User $actor,
        string $reason,
        bool $override,
        ?int $quantity,
        ?string $replacingAllocationId,
    ): OrderItemAllocation {
        return $this->database->transaction(function () use ($line, $sourceType, $sourceId, $actor, $reason, $override, $quantity, $replacingAllocationId) {
            // Its vendor orders, then the order, as everything that changes it does.
            SupplierFulfilmentCommitment::lockOfOrder($line->order);
            $order = $line->order()->lockForUpdate()->firstOrFail();
            /** @var OrderItem $locked */
            $locked = OrderItem::query()->lockForUpdate()->findOrFail($line->id);

            // A change may have replaced the line since the page was opened (D71).
            if ($locked->superseded_by_revision_id !== null) {
                throw AllocationRefused::because('This line was changed and is no longer on the order. Reload the page to see the current one.');
            }

            // A website order's line is filled from the stock its own reservation
            // holds — the Partner's own or Banij's. Allocating another source on top
            // would set aside the same units twice (found 2026-12-14).
            // The same holds for any line filled from the Partner's own units, such as
            // "Send my stock to me" (2026-12-15).
            $held = OrderLineReservation::current($locked);
            $guarded = $held !== null && ($order->source === OrderSource::Website || $held->isPartnerSourced());

            if ($guarded && in_array($held->status, [StockReservationStatus::Active, StockReservationStatus::Committed], true)) {
                throw AllocationRefused::because('This order line already has its stock set aside, so no other source can be allocated to it.');
            }

            // Its units are the Partner's own by now, and move as such. Another source
            // would put units the Partner owns back on sale.
            if ($order->status === OrderStatus::Stored && ($this->isBanijHold($held) || OrderLineReservation::partPicks($locked)->isNotEmpty())) {
                throw AllocationRefused::because('This purchase is already kept at Banij Warehouse as the Partner\'s own stock. To move its units, use Partner stock.');
            }

            // Back on the shelf already, so they cannot be given back again — whether the
            // line's own hold sent them, or parts picked from warehouses did (2026-12-17).
            // So are goods bought from a vendor for it.
            if (($this->isBanijHold($held) || OrderLineReservation::partPicks($locked)->isNotEmpty() || BoughtVendorGoods::withParcel($locked)->isNotEmpty())
                && CourierReturn::query()->where('order_id', $order->id)->where('status', CourierReturnStatus::Received->value)->exists()) {
                throw AllocationRefused::because('The parcel of this order came back and its units are in stock again, so its source can no longer be changed.');
            }

            $blocker = self::blocker($order, $locked);

            if ($blocker !== null) {
                throw AllocationRefused::because($blocker);
            }

            $activeAllocations = OrderItemAllocation::query()
                ->where('order_item_id', $locked->id)
                ->where('status', AllocationStatus::Active)
                ->lockForUpdate()
                ->get();

            $replacing = $replacingAllocationId === null
                ? null
                : $activeAllocations->first(fn (OrderItemAllocation $allocation) => $allocation->public_id === $replacingAllocationId);

            if ($replacingAllocationId !== null && $replacing === null) {
                throw AllocationRefused::because('The allocation being replaced is no longer active.');
            }

            if ($replacing?->fulfilmentCommitment?->goodsAreBeingChecked() === true) {
                throw AllocationRefused::because(__('orders.admin.refused.vendor_goods_being_checked'));
            }

            // Re-confirming an already-active exact source, when nothing is
            // explicitly being replaced, changes nothing. The panel's confirm
            // button is double-clickable and the request is retryable; neither
            // may reserve twice or owe twice.
            $existingSame = $replacing === null
                ? $activeAllocations->first(fn (OrderItemAllocation $allocation) => $this->isSameSource($allocation, $sourceType, $sourceId))
                : null;

            if ($existingSame !== null) {
                return $existingSame;
            }

            $overrideUsed = false;

            if ($replacing !== null && ! $this->canReallocate($order)) {
                if (! $override) {
                    throw AllocationRefused::because(
                        'This line has already been picked or dispatched and can no longer be reallocated.',
                    );
                }

                $overrideUsed = true;
            }

            $replacingId = $replacing?->id;
            $otherActiveQuantity = (int) $activeAllocations
                ->reject(fn (OrderItemAllocation $allocation) => $allocation->id === $replacingId)
                ->sum('quantity');

            $remaining = max(0, (int) $locked->quantity - $otherActiveQuantity);
            $requestedQuantity = $quantity ?? $remaining;

            if ($requestedQuantity <= 0 || $requestedQuantity > $remaining) {
                throw AllocationRefused::because("This line has {$remaining} unit(s) left to allocate.");
            }

            // Re-read live, inside the lock. The panel is a view and can be
            // minutes old; this is the decision. Eligibility is judged
            // against the same `$remaining` just computed, excluding the
            // allocation being replaced, so a like-for-like reallocation of
            // a fully-allocated line is never wrongly refused for "no units
            // left."
            $candidate = $this->candidateFor($locked, $sourceType, $sourceId, $replacing);

            if (! $candidate->isEligible) {
                throw AllocationRefused::because(
                    $candidate->ineligibleReason ?? 'This source can no longer serve this line.',
                );
            }

            // The whole of a wholesale line from a Banij warehouse: its own hold is
            // what the pick decides, unless a Vendor holds it at an agreed rate.
            $asItsHold = $order->source === OrderSource::ErpWholesale
                && $sourceType === AllocationSourceType::Warehouse
                && $requestedQuantity === (int) $locked->quantity
                && ($this->isBanijHold($held) || (($held === null || $held->stock_item_id !== null) && $this->stillNeedsItsStock($order)));

            if ($asItsHold && $held !== null && $this->isBanijHold($held) && ! $this->canReallocate($order) && $held->item?->warehouse?->public_id !== $sourceId) {
                if (! $override) {
                    throw AllocationRefused::because('This line has already been picked or dispatched and can no longer be reallocated.');
                }

                $overrideUsed = true;
            }

            // A hold the line was placed with stays with it whoever is picked. One it has
            // only because a warehouse was picked goes once Vendors have the whole line,
            // at once or a part each, and not before: the order still needs it. Whichever
            // source is replaced: a part picked since may be all that is left of the pick.
            // Once the order is picked or sent its units may have left, so only by the override.
            $fromVendors = $sourceType === AllocationSourceType::Warehouse ? 0 : $requestedQuantity + (int) $activeAllocations
                ->reject(fn (OrderItemAllocation $allocation) => $allocation->id === $replacingId || $allocation->source_type === AllocationSourceType::Warehouse)
                ->sum('quantity');

            if ($held !== null && $locked->stock_reservation_id === null && $fromVendors === (int) $locked->quantity
                && $this->isBanijHold($held) && ($override || $this->canReallocate($order))) {
                $overrideUsed = $overrideUsed || ! $this->canReallocate($order);
                $this->letGo($held, $order, $actor, $reason);
            }

            if ($replacing !== null) {
                $this->standDown($replacing, $held, $order, $actor, $reason);
            }

            return $this->commitTo($locked, $candidate, $replacing, $actor, $reason, $overrideUsed, $requestedQuantity, $asItsHold, $held);
        });
    }

    /**
     * Give up the source a line was on, so a different one can take it.
     *
     * Reservation released, and the Vendor's order and payable ended together — a
     * released reservation with a live payable would owe a Supplier for stock nobody is
     * holding, and the reverse would hold stock nobody is paying for. What Banij bought
     * from it already stays paid for, and is Banij's to keep.
     *
     * `$keeps` is the line's own hold, which is not this source's to give up: it
     * moves with the next pick, stays with the line, or was let go already.
     */
    protected function standDown(OrderItemAllocation $current, ?StockReservation $keeps, Order $order, User $actor, string $reason): void
    {
        $reservation = $current->reservation;

        if ($reservation !== null && $reservation->id !== $keeps?->id) {
            $this->letGo($reservation, $order, $actor, $reason);
        }

        // A non-ready-stock allocation never held a reservation at all (see
        // commitTo()) -- its capacity commitment is what standing down must
        // release instead, correction 10.
        if ($current->fulfilmentCommitment !== null) {
            $this->vendorOrders->handle($current->fulfilmentCommitment, $actor, $order->reference.': the line was given to another source. '.$reason);
        } elseif ($current->payable !== null) {
            // Given to a Vendor before it accepted its lines (D131): only a payable stands for it.
            $this->cancellations->cancelOne($current->payable, 'Line reallocated to another source: '.$reason, $actor->id);
        }

        $current->forceFill([
            'status' => AllocationStatus::Superseded,
            'released_by' => $actor->id,
            'released_at' => now(),
            'release_reason' => $reason,
        ])->save();
    }

    /** Units a source no longer holds for the line go back to where they came from. */
    protected function letGo(StockReservation $reservation, Order $order, User $actor, string $reason): void
    {
        if ($reservation->status === StockReservationStatus::Active) {
            $this->reservations->release($reservation, 'Reallocated: '.$reason, $actor->id);
        } elseif ($this->isBanijHold($reservation)) {
            // Being worked on already, for a paid order: back on sale just the same.
            $this->stock->giveBack($reservation, $order, $order->reference.': reallocated. '.$reason);
        }
    }

    /**
     * Reserve the chosen source and write the decision.
     *
     * @throws AllocationRefused
     */
    protected function commitTo(
        OrderItem $line,
        AllocationCandidate $candidate,
        ?OrderItemAllocation $superseded,
        User $actor,
        string $reason,
        bool $overrideUsed,
        int $quantity,
        bool $asItsHold,
        ?StockReservation $held,
    ): OrderItemAllocation {
        $currency = Currency::from($line->currency_code);
        $key = 'order-line-allocation:'.$line->public_id.':'.Str::lower((string) Str::ulid());

        // Locked up front, before anything that references this row: an
        // OrderItemAllocation insert below takes an implicit FK share lock
        // on the offer the instant it's created, and RecordSupplierFulfilmentCommitment
        // locks it again for update. Two concurrent transactions that both
        // insert the allocation first and only then try to lock the offer
        // deadlock on that lock upgrade (a real failure this action's own
        // concurrency test caught) -- taking the strongest lock first, in
        // the same order every transaction takes it, is what rules that out.
        $offer = $candidate->sourceType === AllocationSourceType::SupplierOffer
            ? SupplierOffer::query()->where('public_id', $candidate->sourceId)->lockForUpdate()->firstOrFail()
            : null;

        $linkedStockItem = null;
        $warehouse = null;

        if ($offer === null) {
            $warehouse = Warehouse::query()->where('public_id', $candidate->sourceId)->first();

            // Not a warehouse's own public id: this candidate reaches a
            // *different* product/variation through a confirmed
            // ProductSourceLink, so `sourceId` names the stock item itself
            // (see AllocationCandidate's own docblock).
            if ($warehouse === null) {
                $linkedStockItem = StockItem::query()->with('warehouse')->where('public_id', $candidate->sourceId)->firstOrFail();
                $warehouse = $linkedStockItem->warehouse;
            }
        }

        // on_demand/pre_order never hold physical stock -- no reservation is
        // taken, and none of StockReservations' own machinery runs for them
        // (corrections 5/6). Their capacity is enforced separately, below,
        // once the allocation itself exists.
        $isNonReadyStockOffer = $offer !== null && $offer->supply_mode !== SupplyMode::ReadyStock;
        $reservation = match (true) {
            $isNonReadyStockOffer => null,
            $asItsHold && $warehouse !== null => $this->holdThere($line, $held, $warehouse, $linkedStockItem, $actor, $reason),
            default => $this->reserve($line, $offer, $warehouse, $linkedStockItem, $quantity, ReservationKind::OnlinePayment, $key),
        };

        // A Vendor's units are held as long as its order for them stands, not for the
        // minutes a customer has to pay (2026-12-29).
        if ($reservation !== null && $offer !== null) {
            $this->reservations->holdUntilHandover($reservation);
        }

        // A part of a line nothing else holds, from a Banij warehouse: these units
        // are all that is set aside for it (found 2026-12-17: the hold lapsed and the
        // units left uncounted). Paid for, they go on to be worked on, as payment
        // does with a line's units. Before payment they are held as long as the
        // customer has to pay, or as staff have the order on hold (2026-12-27), and the
        // payment commits them. Where the line's own hold still stands, this one only
        // doubles it, and is left to lapse.
        if ($reservation !== null && ! $asItsHold && $offer === null && $this->nothingHolds($held)) {
            /** @var Order $order */
            $order = $line->order()->with('payment')->firstOrFail();

            if ($this->stillNeedsItsStock($order)) {
                // Until what commits it: a wholesale payment, a cash-on-delivery
                // confirmation, or the review of a held cash-on-delivery order. A
                // storefront payment does not commit it (a Partner's gateway, the Partner's
                // Wallet), so it keeps its window.
                $until = match (true) {
                    $order->source === OrderSource::ErpWholesale => $order->isOnHold() ? CarbonImmutable::now()->addYear() : $order->payment?->expires_at,
                    $order->status === OrderStatus::OnHold && $order->isCashOnDelivery() => CarbonImmutable::now()->addYear(),
                    $order->source === OrderSource::Website && in_array($order->status, self::STOREFRONT_AWAITING_CONFIRMATION, true) => $order->payment?->expires_at,
                    default => null,
                };

                if ($this->stockTaken($order)) {
                    $reservation = $this->reservations->commit($reservation);
                } elseif ($until instanceof CarbonImmutable && $until->isFuture() && $until->greaterThan($reservation->expires_at)) {
                    $this->reservations->extend($reservation, $until);
                }
            }
        }

        try {
            $allocation = OrderItemAllocation::create([
                'order_id' => $line->order_id,
                'order_item_id' => $line->id,
                'source_type' => $candidate->sourceType,
                'warehouse_id' => $warehouse?->id,
                'linked_stock_item_id' => $linkedStockItem?->id,
                'supplier_id' => $offer?->supplier_id,
                'supplier_offer_id' => $offer?->id,
                'supplier_offer_price_change_id' => $offer === null
                    ? null
                    : $this->currentPriceVersionId($offer),

                // Which Product and variation staff actually drew this source
                // from, and how it came to be offered, frozen here so that
                // linking or unlinking Products later never rewrites it.
                'source_product_id' => $candidate->sourceProductId ?? $line->product_id,
                'source_product_variant_id' => $candidate->sourceProductId === null
                    ? $line->product_variant_id
                    : $candidate->sourceProductVariantId,
                'source_match_kind' => $candidate->matchKind,
                'stock_reservation_id' => $reservation?->id,
                'quantity' => $quantity,
                'unit_cost' => $candidate->unitCost,
                'platform_rate' => $candidate->platformRate,
                // Recomputed against the quantity actually being committed,
                // never trusted from the candidate's own figure: that one
                // was computed against the remaining quantity at browse
                // time, which a split allocation may ask for less than.
                'expected_margin' => $candidate->currencyCode === $currency->value
                    ? $candidate->platformRate->minus($candidate->unitCost)->multipliedBy($quantity)
                    : Money::zero($currency),
                'currency_code' => $currency->value,
                'status' => AllocationStatus::Active,
                'allocated_by' => $actor->id,
                'allocated_at' => now(),
                'allocation_reason' => $reason,
                'idempotency_key' => $key,
                'override_by' => $overrideUsed ? $actor->id : null,
                'override_at' => $overrideUsed ? now() : null,
                'override_reason' => $overrideUsed ? $reason : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The partial unique index refused a second active allocation:
            // another request won this line while we were reserving. Give the
            // units straight back rather than stranding them.
            if ($reservation !== null) {
                $this->reservations->release($reservation, 'Allocation lost a race for this line.', $actor->id);
            }

            throw AllocationRefused::because('This line was allocated by someone else a moment ago.');
        }

        // Every line given to a vendor is a purchase request it accepts or rejects (D131).
        if ($offer !== null) {
            try {
                $this->commitments->forAllocation($allocation);
            } catch (FulfilmentCapacityExhausted $exception) {
                throw AllocationRefused::because($exception->getMessage());
            }
        }

        $superseded?->forceFill(['superseded_by_allocation_id' => $allocation->id])->save();

        if ($allocation->createsSupplierPayable()) {
            $this->payables->forAllocation(
                $allocation,
                $superseded === null ? 'staff_allocation' : 'reallocation',
            );
        }

        $this->audit->handle(new AuditEntry(
            action: $superseded === null ? 'order_line.allocated' : 'order_line.reallocated',
            actorId: $actor->id,
            auditableType: OrderItemAllocation::class,
            auditableId: $allocation->id,
            before: $superseded === null ? null : [
                'source_type' => $superseded->source_type->value,
                'allocation' => $superseded->public_id,
            ],
            after: [
                'source_type' => $allocation->source_type->value,
                'source' => $candidate->sourceId,
                'quantity' => $quantity,
                'unit_cost' => $allocation->unit_cost->toDecimal(),
                'expected_margin' => $allocation->expected_margin->toDecimal(),
                'currency' => $currency->value,
                'reservation' => $reservation?->reference,
            ],
            reason: $reason,
            module: PermissionModule::Order->value,
        ));

        return $allocation;
    }

    /** A cash-on-delivery storefront order waiting for its customer to confirm. */
    private const STOREFRONT_AWAITING_CONFIRMATION = [OrderStatus::PendingConfirmation, OrderStatus::CustomerVerificationPending];

    /** A storefront order confirmed, its stock taken, and not yet with a courier. */
    private const STOREFRONT_CONFIRMED = [
        OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::StockReserved,
        OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing, OrderStatus::ReadyForPickup,
        OrderStatus::CourierAssigned,
    ];

    /**
     * Whether the order's stock is taken now: paid for, or a storefront order
     * confirmed, cash on delivery included, which never has a payment time.
     */
    protected function stockTaken(Order $order): bool
    {
        return $order->paid_at !== null
            || ($order->source === OrderSource::Website && in_array($order->status, self::STOREFRONT_CONFIRMED, true));
    }

    /** Whether an order none of whose stock is held still waits for it: not ended, and not kept at Banij Warehouse. */
    protected function stillNeedsItsStock(Order $order): bool
    {
        $waiting = in_array($order->status, [OrderStatus::PaymentPending, OrderStatus::OnHold, OrderStatus::Paid], true)
            || ($order->source === OrderSource::Website
                && in_array($order->status, [...self::STOREFRONT_AWAITING_CONFIRMATION, ...self::STOREFRONT_CONFIRMED], true));

        return $waiting
            && $order->cancelled_at === null
            && $order->fulfillment_status !== OrderFulfillmentStatus::Cancelled
            // Over, though its own status stays Paid when an undelivered order is refunded.
            && ! in_array($order->delivery_status, [OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded], true);
    }

    /** Whether a hold still has Banij's own units set aside, or committed, for its line. */
    protected function isBanijHold(?StockReservation $held): bool
    {
        return $held !== null
            && $held->stock_item_id !== null
            && ($held->status === StockReservationStatus::Active
                || ($held->status === StockReservationStatus::Committed && ! GiveBackOrderStock::wasReturned($held)));
    }

    /**
     * Set the line's units aside in the warehouse staff picked, as the line's own
     * hold: instead of where they are held now, or because nothing holds them.
     * Given back first, so units it needs are never its own in the way; all in the
     * caller's transaction, so a line is never left with none.
     *
     * @throws AllocationRefused
     */
    protected function holdThere(OrderItem $line, ?StockReservation $held, Warehouse $warehouse, ?StockItem $linkedStockItem, User $actor, string $reason): StockReservation
    {
        /** @var Order $order */
        $order = $line->order()->with('payment')->firstOrFail();
        $live = $this->isBanijHold($held) ? $held : null;

        if ($live !== null) {
            // Picked where its units are already: nothing moves.
            if ($linkedStockItem === null ? $live->item?->warehouse_id === $warehouse->id : $live->stock_item_id === $linkedStockItem->id) {
                return $live;
            }

            $this->stock->giveBack($live, $order, $order->reference.': taken from '.$warehouse->name.' instead. '.$reason);
        }

        $sequence = OrderHoldReservation::query()->where('order_item_id', $line->id)->count() + 1;
        $reservation = $this->reserve($line, null, $warehouse, $linkedStockItem, (int) $line->quantity, $held->kind ?? ReservationKind::OnlinePayment, $order->reference.'-L'.$line->line_number.'-S'.$sequence);

        OrderHoldReservation::query()->create([
            'order_receivable_collection_id' => null,
            'order_item_id' => $line->id,
            'stock_reservation_id' => $reservation->id,
            'purpose' => OrderHoldReservation::SOURCE_PICKED,
            'sequence' => $sequence,
        ]);

        return $this->keep($order, $reservation, $live);
    }

    /**
     * Hold what was just set aside for as long as the order needs it: committed
     * when it is paid for, as payment does with a line's units; otherwise as long
     * as `$live` held, as the customer has to pay, or as the order waits on hold.
     */
    protected function keep(Order $order, StockReservation $reservation, ?StockReservation $live): StockReservation
    {
        if ($live === null ? $order->paid_at !== null : $live->status === StockReservationStatus::Committed) {
            return $this->reservations->commit($reservation);
        }

        $onHold = $order->status === OrderStatus::OnHold || $order->isOnHold();
        $until = collect([$live?->expires_at, $order->payment?->expires_at, $onHold ? CarbonImmutable::now()->addYear() : null])->filter()->max();

        if ($until instanceof CarbonImmutable && $until->isFuture()) {
            $this->reservations->extend($reservation, $until);
        }

        return $reservation;
    }

    /** Whether nothing of the line's own stands: no hold, one that ended, or one whose units went back. */
    protected function nothingHolds(?StockReservation $held): bool
    {
        return $held === null
            || ! in_array($held->status, [StockReservationStatus::Active, StockReservationStatus::Committed], true)
            || ($held->status === StockReservationStatus::Committed && ! $held->isPartnerSourced() && GiveBackOrderStock::wasReturned($held));
    }

    /**
     * @throws AllocationRefused
     */
    protected function reserve(
        OrderItem $line,
        ?SupplierOffer $offer,
        ?Warehouse $warehouse,
        ?StockItem $linkedStockItem,
        int $quantity,
        ReservationKind $kind,
        string $reference,
    ): StockReservation {
        $account = $line->order->businessAccount;

        if ($offer !== null) {
            return $this->reservations->reserveFromSupplier($offer, $quantity, $kind, $reference, $account);
        }

        // A confirmed cross-catalogue link reserves against the *linked*
        // product/variation, never the order line's own — that is the whole
        // point of the link. Either way in the warehouse staff picked, and no
        // other: a pick that another warehouse filled was not the pick.
        $product = $linkedStockItem !== null ? $linkedStockItem->product : $line->product;
        $variant = $linkedStockItem !== null
            ? ($linkedStockItem->product_variant_id === null ? null : $linkedStockItem->variant)
            : ($line->product_variant_id === null ? null : $line->variant);

        // A product removed from the catalogue since: nothing of it can be set aside.
        if ($product === null) {
            throw AllocationRefused::because('This line\'s product is no longer in the catalogue, so no stock can be set aside for it.');
        }

        try {
            return $this->reservations->reserve($product, $variant, $quantity, $kind, $reference, $account, $warehouse?->id);
        } catch (InventoryRefused $refused) {
            throw AllocationRefused::because($refused->getMessage());
        }
    }

    /**
     * The rate version in force for this offer, which the payable and the
     * snapshot must both answer to.
     *
     * @throws AllocationRefused when the offer has no priced history to point at
     */
    protected function currentPriceVersionId(SupplierOffer $offer): int
    {
        $version = $offer->priceHistory()
            ->where('effective_from', '<=', now())
            ->latest('effective_from')
            ->latest('id')
            ->first();

        if ($version === null) {
            throw AllocationRefused::because('This Vendor offer has no effective rate to allocate against.');
        }

        return $version->id;
    }

    protected function isSameSource(OrderItemAllocation $allocation, AllocationSourceType $type, string $sourceId): bool
    {
        if ($allocation->source_type !== $type) {
            return false;
        }

        if ($type !== AllocationSourceType::Warehouse) {
            return $allocation->offer?->public_id === $sourceId;
        }

        return $allocation->linked_stock_item_id !== null
            ? $allocation->linkedStockItem?->public_id === $sourceId
            : $allocation->warehouse?->public_id === $sourceId;
    }

    /**
     * @throws AllocationRefused
     */
    protected function candidateFor(
        OrderItem $line,
        AllocationSourceType $type,
        string $sourceId,
        ?OrderItemAllocation $excluding,
    ): AllocationCandidate {
        foreach ($this->candidates->forLine($line, $excluding) as $candidate) {
            if ($candidate->sourceType === $type && $candidate->sourceId === $sourceId) {
                return $candidate;
            }
        }

        throw AllocationRefused::because('That source does not serve this product.');
    }

    /**
     * Whether this order is still early enough to change its mind.
     *
     * Reallocation is allowed only before picking, dispatch or any other
     * irreversible fulfilment step (§20, §21) — once picking has started, or
     * the line has been handed to a courier, the source can no longer change
     * except through the explicit override {@see handle()} accepts (gated by
     * {@see OrderPolicy::overrideFulfilmentState()}).
     *
     * Written as an exhaustive `match` rather than a comparison: a new
     * fulfilment or delivery status added later fails the build here until
     * someone states what it means for reallocation, rather than silently
     * falling through a default.
     */
    protected function canReallocate(Order $order): bool
    {
        $fulfilmentAllows = match ($order->fulfillment_status) {
            OrderFulfillmentStatus::PendingReview,
            OrderFulfillmentStatus::SourceAllocationPending,
            OrderFulfillmentStatus::SupplierConfirmationPending,
            OrderFulfillmentStatus::Processing,
            OrderFulfillmentStatus::OnHold => true,

            OrderFulfillmentStatus::Picking,
            OrderFulfillmentStatus::Packing,
            OrderFulfillmentStatus::ReadyForDispatch,
            OrderFulfillmentStatus::PartiallyFulfilled,
            OrderFulfillmentStatus::Fulfilled,
            OrderFulfillmentStatus::Cancelled => false,
        };

        return $fulfilmentAllows && $this->isBeforeDispatch($order);
    }

    /**
     * The dispatch half of {@see canReallocate()}, exhaustive for the same
     * reason: a courier handover is the point after which the source can no
     * longer change.
     */
    protected function isBeforeDispatch(Order $order): bool
    {
        return match ($order->delivery_status) {
            OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::OnHold => true,

            OrderDeliveryStatus::CourierAssigned,
            OrderDeliveryStatus::Shipped,
            OrderDeliveryStatus::InTransit,
            OrderDeliveryStatus::OutForDelivery,
            OrderDeliveryStatus::Delivered,
            OrderDeliveryStatus::PartiallyDelivered,
            OrderDeliveryStatus::FailedDelivery,
            OrderDeliveryStatus::ReturnRequested,
            OrderDeliveryStatus::Returned,
            OrderDeliveryStatus::Refunded,
            OrderDeliveryStatus::Cancelled => false,
        };
    }
}
