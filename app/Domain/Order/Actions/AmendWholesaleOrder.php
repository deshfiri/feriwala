<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\SensitiveActionGuard;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\Concerns\RecordsOrderAmendment;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\RecalculatedDelivery;
use App\Domain\Order\Data\RevisableOrderState;
use App\Domain\Order\Data\WholesaleChangeFunding;
use App\Domain\Order\Data\WholesaleChangeLine;
use App\Domain\Order\Data\WholesaleChangeQuote;
use App\Domain\Order\Data\WholesaleOrderMoney;
use App\Domain\Order\Enums\OrderRevisionSection;
use App\Domain\Order\Enums\OrderRevisionStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\RevisionCourierConsequence;
use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Queries\DeliveryAfterChange;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\PriceWholesaleChange;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\Supplier\Actions\AccrueSupplierPayable;
use App\Domain\Supplier\Actions\AllocateSupplierOrderLine;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Actions\QualifySupplierPayablePayment;
use App\Domain\Supplier\Data\SupplierAllocation;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Exceptions\SupplierAllocationRefused;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Wholesale\WholesaleCouponRevaluation;
use App\Models\User;
use App\Notifications\Orders\WholesaleOrderChanged;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Change a wholesale order the business has paid for, until it is sent (D71):
 * who it goes to, its products and quantities, and — for staff — its prices,
 * the discount, the delivery charge and one additional charge. One save is one
 * applied, append-only revision with a reason, exactly as a storefront order's
 * ({@see AmendOrder}).
 *
 * Under a lock on the order and in one transaction:
 *
 *   - the order is locked, held to the revision the person saw, and checked:
 *     paid, not sent, and no courier holding what would change;
 *   - the server prices it ({@see PriceWholesaleChange}), its delivery charge
 *     again too when its quantities or its address changed (D161);
 *   - every changed line is superseded, never edited: what it held goes back
 *     ({@see GiveBackOrderStock}), and the new line's stock is held and
 *     committed the way placing the order does — so a shortfall of any one
 *     product undoes everything;
 *   - the difference against what the order holds is charged to or given back to
 *     the business's wallet, once ({@see SettleWholesaleChange}), and a wallet
 *     that cannot cover it undoes everything too. The Platform fee is part of it,
 *     worked out again at the order's own rate ({@see WholesalePlatformFee}, D140);
 *   - the order's figures change only to the revision's, which the database
 *     verifies, and the business is told once it commits.
 *
 * **Staff** may change it until a courier is booked. **The business** may change
 * its products and quantities until Banij starts on it, the same window in
 * which it may cancel it; prices and charges are never its to set.
 *
 * {@see preview()} does the same and rolls it back, without touching money.
 */
class AmendWholesaleOrder
{
    use RecordsOrderAmendment;

    public const BY_STAFF = 'staff';

    public const BY_PARTNER = 'partner';

    public function __construct(
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected OrderRevisionEligibility $eligibility,
        protected ReviseOrderDetails $details,
        protected PriceWholesaleChange $pricer,
        protected SettleWholesaleChange $money,
        protected CloseWholesaleChange $close,
        protected GiveBackOrderStock $stock,
        protected StockReservations $reservations,
        protected StockEnforcement $enforcement,
        protected AllocateSupplierOrderLine $allocate,
        protected AccrueSupplierPayable $accrue,
        protected CancelSupplierPayable $cancelPayable,
        protected QualifySupplierPayablePayment $qualifyPayable,
        protected ReversePartnerPurchase $partnerPurchases,
        protected SensitiveActionGuard $guard,
        protected RecordAuditLog $audit,
        protected WholesaleCouponRevaluation $couponRevaluation,
        protected WholesalePlatformFee $platformFee,
        protected DeliveryAfterChange $deliveryAfter,
    ) {}

    /**
     * @throws OrderRevisionRefused
     * @throws AuthorizationException
     */
    public function handle(User $actor, Order $order, OrderAmendment $request): OrderRevision
    {
        return $this->save($actor, $order, $request, byAccount: false);
    }

    /**
     * The business changing its own order, from its own panel. The caller has
     * found the order through the person's own account.
     *
     * @throws OrderRevisionRefused
     */
    public function handleForAccount(User $actor, Order $order, OrderAmendment $request): OrderRevision
    {
        return $this->save($actor, $order, $request, byAccount: true);
    }

    /**
     * The business's change that waited for money, made now. Only inside
     * {@see exclusively()}, where the caller has locked the change itself.
     *
     * @param  Money  $agreed  the total the business agreed to
     * @param  Payment|null  $paidOnline  the online payment that funds it, when one does
     * @param  Closure|null  $beforeMoney  run once everything but the money is done
     *
     * @throws OrderRevisionRefused
     */
    public function makeWaitingChange(User $actor, Order $order, OrderAmendment $request, Money $agreed, ?Payment $paidOnline = null, ?Closure $beforeMoney = null): OrderRevision
    {
        return $this->apply($actor, $order, $request, preview: false, byAccount: true, paidOnline: $paidOnline, agreed: $agreed, making: true, beforeMoney: $beforeMoney)[0];
    }

    /**
     * Run `$work` as the only thing changing this order, in one transaction with
     * the order locked. What vendors were given for it is locked before it, as
     * whatever moves one of them does. Everything else is locked after it, in one
     * order — a waiting change, the payments, the stock, and the wallet last — so
     * two ways of changing orders never wait on each other.
     *
     * @template T
     *
     * @param  Closure(Order): T  $work
     * @return T
     *
     * @throws OrderRevisionRefused when somebody else is changing it
     * @throws UniqueConstraintViolationException when the work repeats what was already saved
     */
    public function exclusively(Order $order, Closure $work): mixed
    {
        try {
            return $this->lock->run(
                key: 'order-revision:'.$order->id,
                callback: fn () => $this->database->transaction(function () use ($order, $work) {
                    SupplierFulfilmentCommitment::lockOfOrder($order);

                    return $work(Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail());
                }),
                ttlSeconds: 60,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        }
    }

    /**
     * What the business's change comes to and what its wallet has for it, refused
     * for the same reasons saving it would be — except the wallet. Keeps nothing.
     *
     * @throws OrderRevisionRefused
     */
    public function fundingForAccount(User $actor, Order $order, OrderAmendment $request): WholesaleChangeFunding
    {
        $connection = $this->database->connection();
        $connection->beginTransaction();

        try {
            [, $standing, $quote] = $this->apply($actor, $order, $request, preview: true, byAccount: true);

            if ($quote === null) {
                throw OrderRevisionRefused::because('change_needs_no_payment', 'wallet');
            }

            return new WholesaleChangeFunding($quote, $standing->dueFor($quote->total), $this->money->spendable($order));
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(User $actor, Order $order, OrderAmendment $request): array
    {
        return $this->dryRun($actor, $order, $request, byAccount: false);
    }

    /**
     * @return array<string, mixed>
     */
    public function previewForAccount(User $actor, Order $order, OrderAmendment $request): array
    {
        return $this->dryRun($actor, $order, $request, byAccount: true);
    }

    /**
     * Whether a wholesale order's products and money may change at all now, and
     * if not, why — the same for both, before anybody's own limits.
     */
    public function moneyBlocker(Order $order): ?string
    {
        return match (true) {
            $order->source !== OrderSource::ErpWholesale => 'items_unsupported',
            $order->status === OrderStatus::PaymentPending => 'wholesale_unpaid',
            $order->status !== OrderStatus::Paid || $order->paid_at === null || $order->payment?->status->isSettled() !== true => 'wholesale_not_open',
            // Paid under an earlier rule, when not all of it was paid upfront (D34).
            ! $order->usesFullPaymentModel() => 'wholesale_legacy_payment',
            // Ships units the Partner already owns: the order is for their delivery only.
            $order->shipsPartnerStock() => 'wholesale_own_stock',
            // From before the store-or-deliver choice, credited to the Partner's own stock.
            $this->creditedToPartner($order) => 'wholesale_credited_stock',
            default => null,
        };
    }

    /** Whether the business that placed it may change its products now. */
    public static function accountMayChange(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale
            && $order->status === OrderStatus::Paid
            && OrderStage::of($order) === OrderStage::Confirmed;
    }

    /**
     * @throws OrderRevisionRefused
     * @throws AuthorizationException
     */
    protected function save(User $actor, Order $order, OrderAmendment $request, bool $byAccount, ?Money $agreed = null): OrderRevision
    {
        if (mb_strlen(trim($request->details->reason)) < ReviseOrderDetails::MINIMUM_REASON) {
            throw OrderRevisionRefused::because('reason_required', 'reason');
        }

        try {
            return $this->exclusively($order, fn () => $this->apply($actor, $order, $request, preview: false, byAccount: $byAccount, agreed: $agreed)[0]);
        } catch (UniqueConstraintViolationException) {
            // The same request, racing itself: the one that won is the answer.
            return OrderRevision::query()->where('idempotency_key', $this->key($order, $request))->firstOr(
                fn () => throw OrderRevisionRefused::changed(),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function dryRun(User $actor, Order $order, OrderAmendment $request, bool $byAccount): array
    {
        $connection = $this->database->connection();
        $connection->beginTransaction();

        try {
            [$revision, $standing, $quote] = $this->apply($actor, $order, $request, preview: true, byAccount: $byAccount);

            return ['ok' => true, ...$this->summary($revision, Order::query()->findOrFail($order->id), $standing, $byAccount, movesMoney: $quote !== null)];
        } catch (OrderRevisionRefused $refused) {
            return ['ok' => false, 'refusal' => $refused->refusal, 'field' => $refused->field, 'message' => $refused->getMessage()];
        } catch (AuthorizationException) {
            return ['ok' => false, 'refusal' => 'no_permission', 'field' => 'revision', 'message' => __('orders.revision.no_permission')];
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array{0: OrderRevision, 1: WholesaleOrderMoney, 2: WholesaleChangeQuote|null} the revision, how the order's money stood before it, and what it was priced at
     */
    protected function apply(User $actor, Order $order, OrderAmendment $request, bool $preview, bool $byAccount, ?Payment $paidOnline = null, ?Money $agreed = null, bool $making = false, ?Closure $beforeMoney = null): array
    {
        // Held already when saving; looking at what a change would do takes the same locks.
        SupplierFulfilmentCommitment::lockOfOrder($order);

        /** @var Order $locked */
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

        if ($locked->source !== OrderSource::ErpWholesale) {
            throw OrderRevisionRefused::because('items_unsupported', 'lines');
        }

        if (! $preview) {
            $existing = OrderRevision::query()->where('idempotency_key', $this->key($locked, $request))->first();

            if ($existing !== null) {
                return [$existing, $this->money->standing($locked, $paidOnline), null];
            }
        }

        if ($locked->revision_number !== $request->details->baseRevision) {
            throw OrderRevisionRefused::changed();
        }

        $blocker = $this->eligibility->blocker($locked);

        if ($blocker !== null) {
            throw OrderRevisionRefused::because($blocker);
        }

        if ($byAccount) {
            $this->assertAccountMay($locked, $request);
        }

        // One still waiting for money was for the order as it is now. Looking at
        // what a change would do lets it go too, and takes that back with the rest.
        $madeWay = $making ? [] : $this->close->makeWay($locked);
        $standing = $this->money->standing($locked, $paidOnline);
        $quote = null;

        $before = RevisableOrderState::current($locked);
        $detailChanges = $this->detailChanges($before, $request);
        $address = $request->details->shippingAddress === [] ? null : ($detailChanges['shipping_address'] ?? null);

        // Corrected alone, an address costs something only where its delivery does (D161).
        $moved = $request->changesMoney() || $address === null ? null : $this->deliveryAfter->for($locked, $address);
        $movesMoney = $moved !== null && ! $moved->amount->equals($locked->delivery);

        if ($request->changesMoney() || $movesMoney) {
            $moneyBlocker = $this->moneyBlocker($locked);

            if ($moneyBlocker !== null) {
                throw $movesMoney
                    ? OrderRevisionRefused::because($moneyBlocker === 'wholesale_unpaid' ? 'delivery_unpaid' : $moneyBlocker)
                    : OrderRevisionRefused::because($moneyBlocker, 'lines');
            }

            if ($movesMoney && $byAccount && ! self::accountMayChange($locked)) {
                throw OrderRevisionRefused::because('account_wholesale_closed');
            }

            $quote = $this->pricer->handle($locked, $request, $byAccount, $address);

            // An order that comes to nothing has no payment left to send, change or
            // cancel it by: giving everything back is what cancelling is for.
            if (! $quote->total->isPositive()) {
                throw OrderRevisionRefused::because('change_to_nothing', 'lines');
            }

            $agreed ??= $preview ? null : $this->amount($request->expectedTotal, $quote->total->currency, 'lines');

            // A price moved since the person was shown what this comes to: they are
            // shown the new figure, never charged it.
            if ($agreed !== null && ! $agreed->equals($quote->total)) {
                throw OrderRevisionRefused::because('change_repriced', 'lines');
            }

            // Somebody who only corrected an address may not know it costs anything.
            if ($agreed === null && $movesMoney && ! $preview) {
                throw OrderRevisionRefused::because('change_unseen');
            }
        }

        $delivery = $quote->recalculated ?? $moved;
        $after = RevisableOrderState::with($before, [
            ...$detailChanges,
            ...$this->moneyChanges($locked, $quote),
            ...($delivery?->columns() ?? []),
        ]);
        $changed = RevisableOrderState::changedColumns($before, $after);
        $this->details->assertRequiredKept($after, $changed);

        $noteBefore = $locked->customer_note;
        $noteAfter = $request->details->noteGiven ? $this->details->clean($request->details->customerNote) : $noteBefore;
        $noteChanged = $noteAfter !== $noteBefore;
        $lineChanges = $quote === null ? [] : array_values(array_filter($quote->entries, fn (array $entry) => $entry['change'] !== null));

        if ($changed === [] && ! $noteChanged && $lineChanges === []) {
            throw OrderRevisionRefused::nothingChanged();
        }

        $sections = $this->sections($changed, $noteChanged, $lineChanges, $before, $after, $request->lines);

        // The business's own change is held by assertAccountMay(), not staff permissions.
        if (! $byAccount) {
            $this->authorize($actor, $sections, $request, $preview);
        }

        $revision = $this->record($actor, $locked, $request, $quote, $standing, $before, $after, $noteBefore, $noteAfter, $lineChanges, $sections, $preview, $byAccount, $paidOnline, $delivery);

        if ($quote !== null && $lineChanges !== []) {
            $this->replaceLines($locked, $revision, $quote, $actor);
        }

        foreach ($madeWay as $gone) {
            $this->close->releaseClaim($gone);
        }

        if ($quote !== null && ! $preview) {
            $beforeMoney?->__invoke();
            $this->settle($locked, $revision, $quote, $standing, $actor, $byAccount, $paidOnline);
        }

        $locked->forceFill([
            ...array_intersect_key(RevisableOrderState::attributes($after, $locked->currency_code), array_flip($changed)),
            'customer_note' => $noteAfter,
            'revision_number' => $revision->revision_number,
        ])->save();

        if (! $preview) {
            // The order's one coupon use, now worth what the change made it (D124).
            if ($quote?->couponDiscount !== null) {
                $this->couponRevaluation->record($locked, $quote->couponDiscount, $actor);
            }

            $this->auditAndTell($actor, $locked, $revision, $changed, $noteChanged, $lineChanges);
        }

        return [$revision, $standing, $quote];
    }

    /**
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    protected function detailChanges(array $before, OrderAmendment $request): array
    {
        $details = $request->details;

        return array_filter([
            'customer' => $this->details->corrected($before['customer'] ?? null, $details->customer, ReviseOrderDetails::CUSTOMER_FIELDS),
            'shipping_address' => $this->details->corrected($before['shipping_address'] ?? null, $details->shippingAddress, ReviseOrderDetails::ADDRESS_FIELDS),
            'billing_address' => $this->details->corrected($before['billing_address'] ?? null, $details->billingAddress, ReviseOrderDetails::ADDRESS_FIELDS),
        ], fn (?array $value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function moneyChanges(Order $order, ?WholesaleChangeQuote $quote): array
    {
        return $quote === null ? [] : [
            'subtotal' => $quote->subtotal,
            'discount' => $quote->discount,
            'delivery' => $quote->delivery,
            'tax' => $quote->tax,
            'tax_included' => $quote->taxIncluded,
            'extra_charge' => $quote->extraCharge,
            'extra_charge_label' => $quote->extraChargeLabel,
            'platform_fee' => $quote->platformFee,
            'total' => $quote->total,
            // A coupon whose whole discount is gone no longer explains anything.
            ...($quote->discount->isZero() && $order->coupon_code !== null ? ['coupon_code' => null] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $lineChanges
     * @param  list<OrderRevisionSection>  $sections
     */
    protected function record(
        User $actor, Order $order, OrderAmendment $request, ?WholesaleChangeQuote $quote, WholesaleOrderMoney $standing,
        array $before, array $after, ?string $noteBefore, ?string $noteAfter, array $lineChanges, array $sections,
        bool $preview, bool $byAccount, ?Payment $paidOnline, ?RecalculatedDelivery $delivery,
    ): OrderRevision {
        $details = $request->details;
        $now = CarbonImmutable::now();
        $total = $quote->total ?? $order->total;
        $reason = trim($details->reason);

        return OrderRevision::create([
            'order_id' => $order->id,
            'revision_number' => $order->revision_number + 1,
            'status' => OrderRevisionStatus::Applied,
            'sections' => array_map(fn (OrderRevisionSection $section) => $section->value, $sections),
            'requested_by' => $actor->id,
            'applied_by' => $actor->id,
            'made_by' => $byAccount ? self::BY_PARTNER : self::BY_STAFF,
            'reason' => $preview && mb_strlen($reason) < ReviseOrderDetails::MINIMUM_REASON ? 'Preview of an amendment' : $reason,
            // A note for staff, written by staff: never by the business.
            'internal_note' => $byAccount ? null : $this->details->clean($details->internalNote),
            'before_snapshot' => ['order' => $before, 'customer_note' => $noteBefore, 'lines' => $this->lineSnapshot($order)],
            'requested_snapshot' => $request->toSnapshot(),
            'final_snapshot' => [
                'order' => $after, 'customer_note' => $noteAfter, 'lines' => [],
                ...($delivery === null ? [] : ['delivery_charge' => $delivery->breakdown]),
            ],
            'currency_code' => $order->currency_code,
            'total_before' => $order->total,
            'total_after' => $total,
            'total_difference' => $total->minus($order->total),
            'stock_difference' => $quote === null ? [] : $this->stockDifference($quote->entries),
            'payment_consequence' => match (true) {
                $quote === null => RevisionPaymentConsequence::None,
                $paidOnline !== null => RevisionPaymentConsequence::PaidOnline,
                $standing->dueFor($total)->isPositive() => RevisionPaymentConsequence::WalletCharged,
                $standing->refundFor($total)->isPositive() => RevisionPaymentConsequence::WalletRefunded,
                default => RevisionPaymentConsequence::None,
            },
            'courier_consequence' => $lineChanges !== [] || in_array(OrderRevisionSection::Addresses, $sections, true)
                ? RevisionCourierConsequence::NotBooked
                : RevisionCourierConsequence::None,
            'fingerprint' => hash('sha256', json_encode([$after, $noteAfter, $request->lines], JSON_THROW_ON_ERROR)),
            'idempotency_key' => $preview ? 'preview:'.Str::uuid() : $this->key($order, $request),
            'requested_at' => $now,
            'applied_at' => $now,
        ]);
    }

    /**
     * Supersede every changed line: give back what it held, then hold and commit
     * stock for what replaces it, and record both sides.
     */
    protected function replaceLines(Order $order, OrderRevision $revision, WholesaleChangeQuote $quote, User $actor): void
    {
        $changed = array_values(array_filter($quote->entries, fn (array $entry) => $entry['change'] !== null));
        $why = 'changed by revision '.$revision->revision_number;

        foreach ($changed as $entry) {
            $this->assertSourceMayMove($entry);
        }

        // Which lines hold units now, in their own name or through a source staff chose,
        // and which of them Banij bought from a vendor.
        $held = [];
        $bought = [];

        // Everything goes back before anything is taken, so units one line gives
        // up are there for another line of the same product.
        foreach ($changed as $entry) {
            $item = $entry['item'];

            if ($item === null) {
                continue;
            }

            $held[$item->id] = $item->stock_reservation_id !== null || $item->activeAllocations()->exists();
            $bought[$item->id] = $this->wasBought($item);
            $hold = OrderLineReservation::current($item);

            // The checkout's, and any a source staff chose raised: none is owed for units no
            // longer here. A vendor's goes with its order; one with none of its own, after it.
            $owed = SupplierPayable::query()->where('order_item_id', $item->id)
                ->whereIn('status', [PayableStatus::Pending->value, PayableStatus::OnHold->value])
                ->orderBy('id')
                ->get();

            $this->stock->line($order, $item->load(['stockReservation', 'activeAllocations']), $actor, $why);

            foreach ($owed as $payable) {
                $this->cancelPayable->cancelOne($payable, $order->reference.': '.$why, $actor->id);

                if ($payable->refresh()->status === PayableStatus::Cancelled) {
                    $this->adjust($revision, RevisionAdjustmentKind::SupplierPayableCancelled, null, null, $payable, ['sku' => $entry['sku']]);
                }
            }

            $this->adjust($revision, RevisionAdjustmentKind::StockReleased, null, null, $hold, ['sku' => $entry['sku'], 'quantity' => $item->quantity]);
        }

        $lineNumber = (int) $order->allItems()->max('line_number');
        $introduced = array_values(array_filter($changed, fn (array $entry) => $entry['line'] !== null));
        // The same order placement holds stock in, so two orders never lock it in opposite orders.
        usort($introduced, fn (array $a, array $b) => [$a['line']->product->id, $a['line']->variant->id ?? 0] <=> [$b['line']->product->id, $b['line']->variant->id ?? 0]);

        foreach ($introduced as $entry) {
            $lineNumber++;
            $replaces = $entry['item']->id ?? 0;
            [$reservation, $allocation] = $this->hold($order, $entry['line'], $lineNumber, hadStock: $held[$replaces] ?? false, bought: $bought[$replaces] ?? false);
            $item = $this->write($order, $revision, $entry['line'], $entry['item'], $lineNumber, $reservation, $allocation);

            if ($reservation !== null) {
                $this->adjust($revision, RevisionAdjustmentKind::StockReserved, null, null, $reservation, ['sku' => $entry['sku'], 'quantity' => $item->quantity]);
            }

            if ($item->isSupplierBacked()) {
                $this->adjust($revision, RevisionAdjustmentKind::SupplierPayableAccrued, null, null, $this->accrue->handle($item), ['sku' => $entry['sku']]);
            }

            $this->recordLine($revision, $entry, $item);
        }

        foreach ($changed as $entry) {
            if ($entry['line'] === null) {
                $this->recordLine($revision, $entry, null);
            }
        }

        foreach ($changed as $entry) {
            $entry['item']?->forceFill(['superseded_by_revision_id' => $revision->id])->save();
        }

        // The order is already paid, so a Vendor's new payable starts out so too.
        $this->qualifyPayable->handle($order, $order->paid_at);
    }

    /** Whether Banij bought goods for the line from a vendor: checked, approved and paid for. */
    protected function wasBought(OrderItem $item): bool
    {
        return SupplierFulfilmentCommitment::query()
            ->where('order_item_id', $item->id)
            ->whereIn('status', [FulfilmentCommitmentStatus::Approved->value, FulfilmentCommitmentStatus::Completed->value])
            ->exists();
    }

    /**
     * A price or a discount moves no units. Where a Vendor supplies the line, or
     * staff chose where it comes from, changing only what it costs would undo
     * that arrangement, and the Vendor's agreed rate with it: refused, and said.
     *
     * Nor does a line change while its Vendor's goods are being checked: how many of them
     * Banij takes, and pays for, is not known yet (2026-12-29: it failed with an error page).
     *
     * @param  array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}  $entry
     *
     * @throws OrderRevisionRefused
     */
    protected function assertSourceMayMove(array $entry): void
    {
        $item = $entry['item'];

        if ($item !== null && $this->goodsAreBeingChecked($item)) {
            throw new OrderRevisionRefused('line_goods_being_checked', __('orders.revision.refused.line_goods_being_checked', ['sku' => $item->sku]), 'lines');
        }

        if ($item === null || $entry['line'] === null || $item->quantity !== $entry['line']->quantity) {
            return;
        }

        $arranged = $item->activeAllocations()->exists() || SupplierPayable::query()
            ->where('order_item_id', $item->id)
            ->where('status', '<>', PayableStatus::Cancelled->value)
            ->exists();

        if ($arranged) {
            throw new OrderRevisionRefused('line_source_arranged', __('orders.revision.refused.line_source_arranged', ['sku' => $item->sku]), 'lines');
        }
    }

    protected function goodsAreBeingChecked(OrderItem $item): bool
    {
        return SupplierFulfilmentCommitment::query()->where('order_item_id', $item->id)->get()
            ->contains(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->goodsAreBeingChecked());
    }

    /**
     * Hold a new line's stock as placing the order does — a Vendor's offer where
     * the product has one, Banij's own otherwise — and commit it, as its payment
     * did for the rest.
     *
     * @param  bool  $hadStock  whether the line it replaces held units: they were just given back, so it never goes on with none
     * @param  bool  $bought  whether Banij bought that line's units from a Vendor: they are its own
     *                        stock by now, and are not bought a second time
     * @return array{0: StockReservation|null, 1: SupplierAllocation|null}
     *
     * @throws OrderRevisionRefused
     */
    protected function hold(Order $order, WholesaleChangeLine $line, int $lineNumber, bool $hadStock, bool $bought): array
    {
        $reference = $order->reference.'-L'.$lineNumber;

        try {
            if ($bought && $this->reservations->canReserve($line->product, $line->variant, $line->quantity, $order->businessAccount)) {
                $reservation = $this->reservations->reserve($line->product, $line->variant, $line->quantity, ReservationKind::OnlinePayment, $reference, $order->businessAccount);

                return [$this->reservations->commit($reservation), null];
            }

            [$reservation, $allocation] = $this->allocate->handle(
                $line->product,
                $line->variant,
                $line->quantity,
                $line->subtotal->currency,
                ReservationKind::OnlinePayment,
                $reference,
                $order->businessAccount,
            );

            return [$this->reservations->commit($reservation), $allocation];
        } catch (SupplierAllocationRefused|InventoryRefused) {
            // With stock not blocking orders, the line goes on with nothing held, as at checkout.
            if (! $hadStock && ! $this->enforcement->enforced()) {
                return [null, null];
            }

            throw new OrderRevisionRefused('insufficient_stock', __('orders.revision.refused.insufficient_stock', ['sku' => $line->sku, 'quantity' => $line->quantity]), 'lines');
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        }
    }

    protected function write(Order $order, OrderRevision $revision, WholesaleChangeLine $line, ?OrderItem $previous, int $lineNumber, ?StockReservation $reservation, ?SupplierAllocation $allocation): OrderItem
    {
        $taxed = ! $line->tax->isZero();

        /** @var OrderItem $item */
        $item = $order->allItems()->create([
            'line_number' => $lineNumber,
            'product_id' => $line->product->id,
            'product_variant_id' => $line->variant?->id,
            'sku' => $line->sku,
            'product_name' => $previous->product_name ?? Str::limit($line->product->name, 157),
            'variant_label' => $previous !== null ? $previous->variant_label : $line->variant?->values
                ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                ->pluck('value')
                ->implode(' / '),
            'quantity' => $line->quantity,
            'currency_code' => $line->subtotal->currency->value,
            'unit_price' => $line->unitPrice,
            'line_subtotal' => $line->subtotal,
            'discount' => $line->discount,
            'tax' => $line->addedTax(),
            'tax_included' => $line->includedTax(),
            'line_total' => $line->total(),
            'tax_code' => $taxed ? $line->tax->code : null,
            'tax_rate_basis_points' => $taxed ? $line->tax->rateBasisPoints : null,
            'tax_mode' => $taxed ? $line->tax->mode->value : null,
            'stock_reservation_id' => $reservation?->id,
            'introduced_by_revision_id' => $revision->id,
            ...($allocation?->lineSnapshot() ?? []),
        ]);

        return $item;
    }

    /**
     * The one charge or refund the whole change comes to, and what of it is the Platform fee.
     *
     * @throws OrderRevisionRefused when the wallet cannot cover what it adds
     */
    protected function settle(Order $order, OrderRevision $revision, WholesaleChangeQuote $quote, WholesaleOrderMoney $standing, User $actor, bool $byAccount, ?Payment $paidOnline): void
    {
        if ($paidOnline !== null) {
            $this->adjust($revision, RevisionAdjustmentKind::BalanceDuePayment, $paidOnline->amount, OrderRevisionAdjustment::DIRECTION_IN, $paidOnline, [
                'payment' => $paidOnline->reference, 'method' => $paidOnline->gateway, 'gateway_reference' => $paidOnline->gateway_reference,
            ]);
            $this->money->invoice($paidOnline);
        }

        $due = $standing->dueFor($quote->total);

        if ($due->isPositive()) {
            $payment = $this->money->charge($order, $revision, $quote, $due, $actor, $paidOnline);
            $this->adjust($revision, RevisionAdjustmentKind::WalletDebit, $due, OrderRevisionAdjustment::DIRECTION_IN, $payment, [
                'payment' => $payment->reference, 'method' => 'wallet', 'wallet_reference' => $payment->gateway_reference,
            ]);
            $this->platformFee->changed($order, $quote->products, $payment);

            return;
        }

        $refund = $standing->refundFor($quote->total);

        if ($refund->isPositive()) {
            foreach ($this->money->giveBack($order, $revision, $refund, $actor, $byAccount, $this->platformFee->leaving($order, $quote->products)) as $request) {
                $this->adjust($revision, RevisionAdjustmentKind::WalletCredit, $request->amount, OrderRevisionAdjustment::DIRECTION_OUT, $request, [
                    'payment' => $request->payment->reference, 'method' => 'wallet', 'wallet_reference' => $request->gateway_refund_reference,
                ]);
            }
        }

        $this->platformFee->changed($order, $quote->products, $paidOnline ?? $revision);
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function assertAccountMay(Order $order, OrderAmendment $request): void
    {
        if ($request->changesMoney() ? ! self::accountMayChange($order) : ! ReviseOrderDetails::accountMayRevise($order)) {
            throw OrderRevisionRefused::because('account_wholesale_closed');
        }

        foreach (['delivery' => $request->delivery, 'discount' => $request->discount, 'extra_charge' => $request->extraCharge] as $field => $given) {
            if ($given !== null) {
                throw OrderRevisionRefused::because('account_wholesale_price_staff_only', $field);
            }
        }
    }

    protected function creditedToPartner(Order $order): bool
    {
        foreach ($this->partnerPurchases->lines($order) as $line) {
            if (! $line['reversed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $changed
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $lineChanges
     */
    protected function auditAndTell(User $actor, Order $order, OrderRevision $revision, array $changed, bool $noteChanged, array $lineChanges): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'order.revised',
            actorId: $actor->id,
            auditableType: Order::class,
            auditableId: $order->id,
            // References, fields and amounts — never a name, phone, email or address.
            before: ['reference' => $order->reference, 'revision_number' => $revision->revision_number - 1, 'total' => $revision->total_before->toDecimal()],
            after: [
                'reference' => $order->reference,
                'revision' => $revision->public_id,
                'revision_number' => $revision->revision_number,
                'made_by' => $revision->made_by,
                'sections' => $revision->sections,
                'fields' => [...$changed, ...($noteChanged ? ['customer_note'] : [])],
                'lines' => array_map(fn (array $entry) => ['sku' => $entry['sku'], 'change' => $entry['change']?->value], $lineChanges),
                'total' => $revision->total_after->toDecimal(),
                'total_difference' => $revision->total_difference->toDecimal(),
                'payment_consequence' => $revision->payment_consequence->value,
                'courier_consequence' => $revision->courier_consequence->value,
            ],
            reason: $revision->reason,
            accountId: $order->business_account_id,
            module: 'order',
            isSensitive: true,
        ));

        $owner = $order->businessAccount->owner;

        if (! $owner instanceof User) {
            return;
        }

        $this->database->connection()->afterCommit(function () use ($owner, $order, $revision): void {
            try {
                $owner->notify(new WholesaleOrderChanged($order, $revision));
            } catch (Throwable $throwable) {
                // The change is made; a missed notice never undoes it.
                report($throwable);
            }
        });
    }

    /**
     * What the editor shows: the order as it would be, and the money — what
     * would be charged or come back, and what the wallet lacks for it.
     *
     * @return array<string, mixed>
     */
    protected function summary(OrderRevision $revision, Order $order, WholesaleOrderMoney $standing, bool $byAccount, bool $movesMoney): array
    {
        // Correcting an address asks for nothing, even on an order not paid for yet.
        $none = Money::zero($order->total->currency);
        $due = $movesMoney ? $standing->dueFor($order->total) : $none;
        $refund = $movesMoney ? $standing->refundFor($order->total) : $none;
        $available = $this->money->spendable($order);
        $short = $due->greaterThan($available) ? $due->minus($available) : Money::zero($due->currency);
        $extra = $order->extra_charge ?? Money::zero($due->currency);

        return [
            'lines' => $order->items()->orderBy('line_number')->get()->map(fn (OrderItem $item) => [
                'sku' => $item->sku,
                'name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->jsonSerialize(),
                'discount' => $item->discount->jsonSerialize(),
                'line_total' => $item->line_total->jsonSerialize(),
            ])->values()->all(),
            'totals' => [
                'subtotal' => $order->subtotal->jsonSerialize(),
                'discount' => $order->discount->jsonSerialize(),
                'delivery' => $order->delivery->jsonSerialize(),
                'delivery_before' => $this->deliveryBefore($revision)->jsonSerialize(),
                'extra_charge' => $extra->jsonSerialize(),
                'tax' => $order->tax->jsonSerialize(),
                'platform_fee' => $order->platformFeeLine(),
                'total' => $order->total->jsonSerialize(),
                'total_before' => $revision->total_before->jsonSerialize(),
                'difference' => $revision->total_difference->jsonSerialize(),
            ],
            'sections' => $revision->sections,
            'payment_consequence' => $revision->payment_consequence->value,
            'payment_consequence_label' => $revision->payment_consequence->label(),
            'stock' => $revision->stock_difference,
            'profit' => null,
            'settlement' => [
                'paid' => $standing->held()->jsonSerialize(),
                'additional' => $due->isPositive() ? $due->jsonSerialize() : null,
                'refund' => $refund->isPositive() ? $refund->jsonSerialize() : null,
                // Only what matters for this change: the wallet, when it has to pay.
                'wallet_available' => $due->isPositive() ? $available->jsonSerialize() : null,
                'shortfall' => $short->isPositive() ? $short->jsonSerialize() : null,
                'message' => $short->isPositive() ? __($byAccount ? 'orders.amend.settlement.short_partner' : 'orders.amend.settlement.short_staff') : null,
            ],
        ];
    }
}
