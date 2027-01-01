<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\SensitiveActionGuard;
use App\Domain\Account\AccountTypeRules;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\PartnerLotWarehouseScope;
use App\Domain\Inventory\Queries\PartnerStockSingleWarehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Actions\Concerns\RecordsOrderAmendment;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\RecalculatedDelivery;
use App\Domain\Order\Data\RevisableOrderState;
use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Data\WebsiteOrderPaymentQuote;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Enums\OrderRevisionSection;
use App\Domain\Order\Enums\OrderRevisionStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\RevisionCourierConsequence;
use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\PartnerMargin;
use App\Domain\Order\Queries\DeliveryAfterChange;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Package\Entitlements;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The Order Details editor's one save (D38, amended 2026-11-26): customer,
 * addresses, note and — for a Storefront order — lines, unit prices, the order
 * discount and the delivery charge, as one applied, append-only revision.
 *
 * Under a lock on the order and in one transaction:
 *
 *   - the order is locked, held to the revision staff saw, and checked against
 *     the state rules — nothing a courier already holds is changed here;
 *   - the order is priced again on the server ({@see PriceWebsiteOrder::requote()}):
 *     kept lines at their frozen price unless staff set another, added lines at
 *     the website's price today, the discount shared exactly, tax per line, and
 *     the delivery charge again when its quantities or its address changed (D161);
 *   - every changed line is superseded, never edited: its stock is released
 *     through {@see StockReservations}, the new line's stock is held the way
 *     placement holds it (the Partner's own units first, central stock for a
 *     Non-Conditional Partner) for as long as its customer has to pay, and
 *     both are recorded as revision lines;
 *   - the money follows: a payment nobody has paid yet is re-recorded at the new
 *     total, a settled payment that is now too much gets a refund request for
 *     exactly the difference; a settled payment never grows here, and a
 *     Partner-gateway order's money never changes here at all (D36);
 *   - the order's columns change only to the revision's final snapshot, which
 *     the database verifies, and the change is audited without customer data;
 *   - the Partner's Storefront profit is brought up to date once committed.
 *
 * {@see preview()} runs exactly this and rolls it back, so what staff are shown
 * before saving is what saving would do.
 */
class AmendOrder
{
    use RecordsOrderAmendment;

    /** Order statuses in which the customer has not yet confirmed or paid. */
    private const UNCONFIRMED = [
        OrderStatus::Draft, OrderStatus::New, OrderStatus::PendingConfirmation,
        OrderStatus::CustomerVerificationPending, OrderStatus::PaymentPending,
    ];

    public function __construct(
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected OrderRevisionEligibility $eligibility,
        protected RecordAuditLog $audit,
        protected ReviseOrderDetails $details,
        protected PriceWebsiteOrder $pricer,
        protected StockReservations $reservations,
        protected PartnerStockSingleWarehouse $singleWarehouse,
        protected PartnerLotWarehouseScope $lotScope,
        protected WholesalePriceResolver $wholesalePrices,
        protected ResolveWebsitePriceRule $priceRules,
        protected Entitlements $entitlements,
        protected CodTerms $codTerms,
        protected SettleStorefrontProfit $settle,
        protected StorefrontProfitCalculator $calculator,
        protected SensitiveActionGuard $guard,
        protected GiveBackOrderStock $stock,
        protected AccountTypeRules $accountTypes,
        protected PlatformFeeTerms $platformFeeTerms,
        protected PartnerMargin $margin,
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
     * The same save made by the business that owns the order, from its own
     * panel (D68): the products and quantities of a cash-on-delivery storefront
     * order, before it reaches processing, at the storefront's own prices.
     * Prices, the discount and the delivery charge stay staff's; staff
     * permissions are not consulted, the rules below are the gate instead.
     *
     * @throws OrderRevisionRefused
     */
    public function handleForAccount(User $actor, Order $order, OrderAmendment $request): OrderRevision
    {
        return $this->save($actor, $order, $request, byAccount: true);
    }

    /**
     * {@see preview()} for {@see handleForAccount()}.
     *
     * @return array<string, mixed>
     */
    public function previewForAccount(User $actor, Order $order, OrderAmendment $request): array
    {
        return $this->dryRun($actor, $order, $request, byAccount: true);
    }

    /**
     * @throws OrderRevisionRefused
     * @throws AuthorizationException
     */
    protected function save(User $actor, Order $order, OrderAmendment $request, bool $byAccount): OrderRevision
    {
        if (mb_strlen(trim($request->details->reason)) < ReviseOrderDetails::MINIMUM_REASON) {
            throw OrderRevisionRefused::because('reason_required', 'reason');
        }

        try {
            return $this->lock->run(
                key: 'order-revision:'.$order->id,
                callback: fn () => $this->database->transaction(function () use ($actor, $order, $request, $byAccount) {
                    $revision = $this->apply($actor, $order, $request, preview: false, byAccount: $byAccount);

                    if ($byAccount) {
                        $this->assertAccountKeepsProfit($order, $request);
                        $this->assertAccountSellsAboveWholesale($order, $revision);
                    }

                    return $revision;
                }),
                ttlSeconds: 60,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        } catch (UniqueConstraintViolationException) {
            return OrderRevision::query()->where('idempotency_key', $this->key($order, $request))->firstOr(
                fn () => throw OrderRevisionRefused::changed(),
            );
        }
    }

    /**
     * What saving would do, worked out by doing it and rolling it back.
     *
     * @return array<string, mixed>
     */
    public function preview(User $actor, Order $order, OrderAmendment $request): array
    {
        return $this->dryRun($actor, $order, $request, byAccount: false);
    }

    /**
     * @return array<string, mixed>
     */
    protected function dryRun(User $actor, Order $order, OrderAmendment $request, bool $byAccount): array
    {
        $connection = $this->database->connection();
        $connection->beginTransaction();

        try {
            $revision = $this->apply($actor, $order, $request, preview: true, byAccount: $byAccount);

            if ($byAccount) {
                $this->assertAccountKeepsProfit($order, $request);
                $this->assertAccountSellsAboveWholesale($order, $revision);
            }

            return ['ok' => true, ...$this->summary($revision, Order::query()->findOrFail($order->id))];
        } catch (OrderRevisionRefused $refused) {
            return ['ok' => false, 'refusal' => $refused->refusal, 'field' => $refused->field, 'message' => $refused->getMessage()];
        } catch (AuthorizationException) {
            return ['ok' => false, 'refusal' => 'no_permission', 'field' => 'revision', 'message' => __('orders.revision.no_permission')];
        } finally {
            $connection->rollBack();
        }
    }

    protected function apply(User $actor, Order $order, OrderAmendment $request, bool $preview, bool $byAccount = false): OrderRevision
    {
        /** @var Order $locked */
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $key = $this->key($locked, $request);

        if (! $preview) {
            $existing = OrderRevision::query()->where('idempotency_key', $key)->first();

            if ($existing !== null) {
                return $existing;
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

        $before = RevisableOrderState::current($locked);
        $details = $request->details;

        $changes = array_filter([
            'customer' => $this->details->corrected($before['customer'] ?? null, $details->customer, ReviseOrderDetails::CUSTOMER_FIELDS),
            'shipping_address' => $this->details->corrected($before['shipping_address'] ?? null, $details->shippingAddress, ReviseOrderDetails::ADDRESS_FIELDS),
            'billing_address' => $this->details->corrected($before['billing_address'] ?? null, $details->billingAddress, ReviseOrderDetails::ADDRESS_FIELDS),
        ], fn (?array $value) => $value !== null);

        // Corrected alone, an address costs something only where its delivery does (D161).
        $address = $details->shippingAddress === [] ? null : ($changes['shipping_address'] ?? null);
        $moved = $request->changesMoney() || $address === null ? null : $this->deliveryAfter->forStorefrontAddress($locked, $address);
        $plan = $request->changesMoney() || ($moved !== null && ! $moved->amount->equals($locked->delivery))
            ? $this->plan($locked, $request, $address)
            : null;
        $recalculated = $plan === null ? $moved : $plan['delivery'];
        $changes = [...$changes, ...($recalculated?->columns() ?? [])];

        if ($byAccount && $plan !== null && $request->changesMoney()) {
            $this->assertAccountPricesWithinRules($request, $plan);
            $this->assertAccountDiscountWithinMargin($locked, $request, $plan);
        }

        if ($plan !== null) {
            $quote = $plan['quote'];
            $changes = [
                ...$changes,
                'subtotal' => $quote->subtotal,
                'discount' => $quote->discount,
                'delivery' => $quote->delivery,
                'delivery_tax' => $quote->deliveryTax->tax,
                'delivery_tax_mode' => $quote->deliveryTax->mode->value,
                'tax' => $quote->tax->addedTotal(),
                'tax_included' => $quote->tax->includedTotal(),
                'total' => $quote->total,
            ];
        }

        $after = RevisableOrderState::with($before, $changes);
        $changed = RevisableOrderState::changedColumns($before, $after);
        $this->details->assertRequiredKept($after, $changed);
        $noteBefore = $locked->customer_note;
        $noteAfter = $details->noteGiven ? $this->details->clean($details->customerNote) : $noteBefore;
        $noteChanged = $noteAfter !== $noteBefore;
        $lineChanges = $plan === null ? [] : array_values(array_filter($plan['entries'], fn (array $entry) => $entry['change'] !== null));

        if ($changed === [] && ! $noteChanged && $lineChanges === []) {
            throw OrderRevisionRefused::nothingChanged();
        }

        $sections = $this->sections($changed, $noteChanged, $lineChanges, $before, $after, $request->lines);

        // The account's own change is held by assertAccountMay(), not staff permissions.
        if (! $byAccount) {
            $this->authorize($actor, $sections, $request, $preview);
        }

        $currency = Currency::from($locked->currency_code);
        $totalBefore = $locked->total;
        $totalAfter = Money::fromDecimal((string) $after['total'], $currency);
        $consequence = $this->paymentConsequence($locked, $totalBefore, $totalAfter);
        $now = CarbonImmutable::now();

        $revision = OrderRevision::create([
            'order_id' => $locked->id,
            'revision_number' => $locked->revision_number + 1,
            'status' => OrderRevisionStatus::Applied,
            'sections' => array_map(fn (OrderRevisionSection $section) => $section->value, $sections),
            'requested_by' => $actor->id,
            'applied_by' => $actor->id,
            'made_by' => $byAccount ? AmendWholesaleOrder::BY_PARTNER : AmendWholesaleOrder::BY_STAFF,
            'reason' => $preview && mb_strlen(trim($details->reason)) < ReviseOrderDetails::MINIMUM_REASON ? 'Preview of an amendment' : trim($details->reason),
            'internal_note' => $this->details->clean($details->internalNote),
            'before_snapshot' => ['order' => $before, 'customer_note' => $noteBefore, 'lines' => $this->lineSnapshot($locked)],
            'requested_snapshot' => $request->toSnapshot(),
            'final_snapshot' => [
                'order' => $after, 'customer_note' => $noteAfter, 'lines' => [],
                ...($recalculated === null ? [] : ['delivery_charge' => $recalculated->breakdown]),
            ],
            'currency_code' => $currency->value,
            'total_before' => $totalBefore,
            'total_after' => $totalAfter,
            'total_difference' => $totalAfter->minus($totalBefore),
            'stock_difference' => $plan === null ? [] : $this->stockDifference($plan['entries']),
            'payment_consequence' => $consequence,
            'courier_consequence' => array_intersect(['shipping_address', 'billing_address'], $changed) !== [] || $lineChanges !== []
                ? RevisionCourierConsequence::NotBooked
                : RevisionCourierConsequence::None,
            'fingerprint' => hash('sha256', json_encode([$after, $noteAfter, $request->lines], JSON_THROW_ON_ERROR)),
            'idempotency_key' => $preview ? 'preview:'.Str::uuid() : $key,
            'requested_at' => $now,
            'applied_at' => $now,
        ]);

        // A Conditional account's wallet must still cover the order once changed (D67).
        $coverBefore = $plan === null ? null : $this->accountTypes->walletCoverForItems(
            $locked->items()->with(['stockReservation', 'product', 'variant'])->get(),
            $locked->delivery,
        );

        if ($plan !== null && $lineChanges !== []) {
            $this->replaceLines($locked, $revision, $plan['entries'], $plan['website']);
        }

        if ($plan !== null && $coverBefore !== null) {
            $this->accountTypes->assertCanAmend(
                $locked->businessAccount,
                $locked,
                $coverBefore,
                $this->accountTypes->walletCoverForItems(
                    $locked->items()->with(['stockReservation', 'product', 'variant'])->get(),
                    $plan['quote']->delivery,
                ),
            );
        }

        if ($consequence !== RevisionPaymentConsequence::None && $plan !== null) {
            $this->settleMoney($actor, $locked, $revision, $consequence, $plan['quote'], $totalBefore, $totalAfter);
        }

        $attributes = RevisableOrderState::attributes($after, $currency->value);

        // The products the Platform fee is on, before and after (D140).
        $products = $plan === null ? null : [
            $locked->subtotal->minus($locked->discount)->minus($locked->tax_included),
            $plan['quote']->subtotal->minus($plan['quote']->discount)->minus($plan['quote']->tax->includedTotal()),
        ];

        $locked->forceFill([
            ...array_intersect_key($attributes, array_flip($changed)),
            'customer_note' => $noteAfter,
            'revision_number' => $revision->revision_number,
        ])->save();

        if (! $preview) {
            $this->audit->handle(new AuditEntry(
                action: 'order.revised',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                // References, fields and amounts — never the customer's name,
                // phone, email or address themselves.
                before: ['reference' => $locked->reference, 'revision_number' => $revision->revision_number - 1, 'total' => $totalBefore->toDecimal()],
                after: [
                    'reference' => $locked->reference,
                    'revision' => $revision->public_id,
                    'revision_number' => $revision->revision_number,
                    'sections' => $revision->sections,
                    'fields' => [...$changed, ...($noteChanged ? ['customer_note'] : [])],
                    'lines' => array_map(fn (array $entry) => ['sku' => $entry['sku'], 'change' => $entry['change']->value], $lineChanges),
                    'total' => $totalAfter->toDecimal(),
                    'total_difference' => $totalAfter->minus($totalBefore)->toDecimal(),
                    'payment_consequence' => $revision->payment_consequence->value,
                    'courier_consequence' => $revision->courier_consequence->value,
                ],
                reason: $revision->reason,
                accountId: $locked->business_account_id,
                module: 'order',
                isSensitive: true,
            ));

            if ($products !== null) {
                $this->recordPlatformFeeChange($actor, $locked, $revision, ...$products);
            }

            $this->settle->syncAfterCommit($locked);
        }

        return $revision;
    }

    /**
     * The Platform fee follows the products (D140): the audit log keeps what an
     * edit made of it. Nothing of it has been taken yet, so no money moves.
     */
    protected function recordPlatformFeeChange(User $actor, Order $order, OrderRevision $revision, Money $productsBefore, Money $productsAfter): void
    {
        $percent = $this->platformFeeTerms->of($order)?->percent;

        if ($percent === null) {
            return;
        }

        $before = $productsBefore->percentage($percent);
        $after = $productsAfter->percentage($percent);

        if ($before->equals($after)) {
            return;
        }

        $this->audit->handle(new AuditEntry(
            action: 'platform_fee.recalculated',
            actorId: $actor->id,
            auditableType: Order::class,
            auditableId: $order->id,
            before: ['products' => $productsBefore->toDecimal(), 'amount' => $before->toDecimal()],
            after: [
                'order' => $order->reference,
                'revision' => $revision->public_id,
                'percent' => $percent,
                'products' => $productsAfter->toDecimal(),
                'amount' => $after->toDecimal(),
            ],
            reason: $revision->reason,
            accountId: $order->business_account_id,
            module: 'order',
        ));
    }

    /**
     * The order's lines and amounts as staff asked for them, priced on the
     * server, and what that means for each line.
     *
     * @param  array<string, mixed>|null  $address  the delivery address as it would be; null when it is not changed
     * @return array{website: Website, quote: WebsiteOrderQuote, delivery: RecalculatedDelivery|null, entries: list<array{item: OrderItem|null, line: WebsiteOrderLine|null, change: RevisionLineChange|null, sku: string}>}
     */
    protected function plan(Order $order, OrderAmendment $request, ?array $address): array
    {
        if ($order->source !== OrderSource::Website || $order->website_id === null) {
            throw OrderRevisionRefused::because('items_unsupported', 'lines');
        }

        // The customer paid the payment gateway fee on this total (D54): changing
        // what the order costs would leave the fee out of step with it.
        if ($order->payment_fee->isPositive()) {
            throw OrderRevisionRefused::because('gateway_fee', 'lines');
        }

        if ($order->payment?->isPartnerOwned() === true) {
            throw OrderRevisionRefused::because('partner_gateway', 'lines');
        }

        /** @var Website $website */
        $website = Website::query()->withManualChannel()->with('businessAccount')->findOrFail($order->website_id);
        $currency = Currency::from($order->currency_code);
        $items = $order->items()->with(['product.category.parent', 'variant', 'stockReservation'])->orderBy('line_number')->get()->keyBy('public_id');

        $requested = $request->lines ?? $items->map(fn (OrderItem $item) => [
            'id' => $item->public_id, 'sku' => null, 'quantity' => $item->quantity, 'unit_price' => null,
        ])->values()->all();

        $wanted = [];
        $seen = [];

        foreach ($requested as $line) {
            if ($line['quantity'] < 1) {
                throw OrderRevisionRefused::because('quantity_invalid', 'lines');
            }

            $unitPrice = $this->amount($line['unit_price'], $currency, 'lines');

            if ($line['id'] !== null) {
                /** @var OrderItem|null $item */
                $item = $items->get($line['id']);

                if ($item === null || isset($seen[$line['id']])) {
                    throw OrderRevisionRefused::because('line_unknown', 'lines');
                }

                $seen[$line['id']] = true;
                // Deleted from the website since, it is still what this line was sold from.
                $selection = $item->website_product_id === null ? null : WebsiteProduct::withTrashed()->find($item->website_product_id);

                // Never listed on the website: a product a manual order may hold all the same (D144).
                if ($item->product === null || ($selection === null && ! $order->placed_manually)) {
                    throw OrderRevisionRefused::because('line_unknown', 'lines');
                }

                $wanted[] = [
                    'item' => $item,
                    'request' => ['sku' => $item->sku, 'quantity' => $line['quantity'], 'unit_price' => $unitPrice ?? $item->unit_price, 'kept' => ['selection' => $selection, 'product' => $item->product, 'variant' => $item->variant]],
                ];

                continue;
            }

            $sku = trim((string) $line['sku']);

            if ($sku === '') {
                throw OrderRevisionRefused::because('line_unknown', 'lines');
            }

            $wanted[] = ['item' => null, 'request' => ['sku' => $sku, 'quantity' => $line['quantity'], 'unit_price' => $unitPrice, 'kept' => null]];
        }

        if ($wanted === []) {
            throw OrderRevisionRefused::because('no_lines', 'lines');
        }

        $discount = $this->amount($request->discount, $currency, 'discount') ?? $order->discount;
        $delivery = $this->amount($request->delivery, $currency, 'delivery') ?? $order->delivery;

        $priced = fn (Money $delivery): WebsiteOrderQuote => $this->pricer->requote(
            $website,
            array_map(fn (array $entry) => $entry['request'], $wanted),
            $discount,
            $delivery,
            taxAt: $order->placed_at ?? CarbonImmutable::now(),
            // A coupon's discount stays on the lines it was given for (D44).
            discountWeights: $order->coupon_code === null ? null : array_filter(
                array_map(fn (array $entry) => $entry['item']?->discount, $wanted),
            ),
            wholeCatalogue: $order->placed_manually,
        );

        try {
            $quote = $priced($delivery);
            $again = $request->delivery !== null ? null : $this->deliveryAfter->for($order, $address, $request->lines === null ? null : $this->deliveryAfter->weigh(
                array_map(fn (WebsiteOrderLine $line) => [$line->variant ?? $line->product, $line->quantity], $quote->lines),
            ));

            if ($again !== null && ! $again->amount->equals($delivery)) {
                $followed = $priced($again->amount);

                // Its customer has paid and is not asked again: a charge that
                // would take the order past what they paid stays as it was (D161).
                if ($order->payment?->status->isSettled() === true
                    && $again->amount->greaterThan($delivery)
                    && $followed->total->greaterThan($order->total)) {
                    $again = null;
                } else {
                    $quote = $followed;
                }
            }
        } catch (WebsiteOrderRefused $refused) {
            throw new OrderRevisionRefused('pricing_refused', __('orders.revision.refused.pricing_refused', ['message' => $refused->getMessage()]), 'lines');
        }

        $entries = [];

        foreach ($wanted as $position => $entry) {
            $line = $quote->lines[$position];
            $item = $entry['item'];

            $entries[] = [
                'item' => $item,
                'line' => $line,
                'sku' => $line->sku,
                'change' => match (true) {
                    $item === null => RevisionLineChange::Added,
                    $item->quantity !== $line->quantity => RevisionLineChange::QuantityChanged,
                    ! $this->sameLine($item, $line) => RevisionLineChange::PriceChanged,
                    default => null,
                },
            ];
        }

        foreach ($items as $publicId => $item) {
            if (! isset($seen[$publicId])) {
                $entries[] = ['item' => $item, 'line' => null, 'sku' => $item->sku, 'change' => RevisionLineChange::Removed];
            }
        }

        return ['website' => $website, 'quote' => $quote, 'delivery' => $again, 'entries' => $entries];
    }

    protected function sameLine(OrderItem $item, WebsiteOrderLine $line): bool
    {
        return $item->unit_price->equals($line->unitPrice)
            && $item->line_subtotal->equals($line->subtotal)
            && $item->discount->equals($line->discount)
            && $item->tax->equals($line->addedTax())
            && $item->tax_included->equals($line->includedTax())
            && $item->line_total->equals($line->total());
    }

    /**
     * Supersede every changed line: release what it held, hold stock for what
     * replaces it, write the new lines, and record both sides.
     *
     * @param  list<array{item: OrderItem|null, line: WebsiteOrderLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     */
    protected function replaceLines(Order $order, OrderRevision $revision, array $entries, Website $website): void
    {
        $changed = array_values(array_filter($entries, fn (array $entry) => $entry['change'] !== null));
        $account = $website->businessAccount;
        // On hold, by the step it stopped at: its customer may still have to confirm or pay.
        $confirmed = ! in_array($order->stepBeforeHold(), self::UNCONFIRMED, true);
        $kind = $order->isCashOnDelivery() ? ReservationKind::CashOnDelivery : ReservationKind::OnlinePayment;
        // The end of its customer's time to pay or confirm, which is not a new checkout's.
        $until = $order->payment?->expires_at?->addSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS);

        foreach ($changed as $entry) {
            // Not the one it was placed with, once the order's cancellation was taken back.
            $reservation = $entry['item'] === null ? null : OrderLineReservation::current($entry['item']);

            if ($reservation === null) {
                continue;
            }

            if ($reservation->status === StockReservationStatus::Committed) {
                // Central units the confirmed order moved into processing, not
                // yet dispatched (the state rules guarantee that): they go back
                // through the stock ledger, once, under a key. A
                // Partner's units are only committed at dispatch, so a
                // committed Partner hold means something left already.
                if ($reservation->isPartnerSourced() || $reservation->stock_item_id === null) {
                    throw OrderRevisionRefused::because('stock_committed', 'lines');
                }

                $this->stock->toItsOwner($reservation, StockBucket::Processing, new MovementContext(
                    reason: $order->reference.' revision '.$revision->revision_number.': line amended before dispatch',
                    sourceType: 'stock_reservation',
                    sourceId: $reservation->id,
                    idempotencyKey: 'order-revision:'.$revision->public_id.':returned:'.$reservation->id,
                ));

                $this->adjust($revision, RevisionAdjustmentKind::StockReturnedFromProcessing, null, null, $reservation, ['sku' => $entry['sku'], 'quantity' => $reservation->quantity]);

                continue;
            }

            if ($reservation->status === StockReservationStatus::Active) {
                $this->reservations->release($reservation, $order->reference.' revision '.$revision->revision_number.': line amended');

                $this->adjust($revision, RevisionAdjustmentKind::StockReleased, null, null, $reservation, ['sku' => $entry['sku'], 'quantity' => $reservation->quantity]);
            }
        }

        $introduced = array_values(array_filter($changed, fn (array $entry) => $entry['line'] !== null));
        $warehouse = $this->singleWarehouse->for($account, array_map(fn (array $entry) => [
            'product_id' => $entry['line']->product->id,
            'product_variant_id' => $entry['line']->variant?->id,
            'quantity' => $entry['line']->quantity,
        ], $introduced));

        $lineNumber = (int) $order->allItems()->max('line_number');
        $package = $this->entitlements->activePackage($account)?->package;

        foreach ($introduced as $entry) {
            /** @var WebsiteOrderLine $line */
            $line = $entry['line'];
            $lineNumber++;
            $reservation = $this->lotScope->within($warehouse, fn () => $this->hold($account, $line, $kind, $order->reference.'-R'.$revision->revision_number.'-L'.$lineNumber));

            if ($confirmed) {
                $reservation->isPartnerSourced()
                    ? $this->reservations->holdUntilDispatch($reservation)
                    : $this->reservations->commit($reservation);
            } elseif ($order->isOnHold()) {
                // Waits with the order, as the stock it had when it was held ({@see HoldOrder}).
                $this->reservations->extend($reservation, CarbonImmutable::now()->addYear());
            } elseif ($until?->isFuture() === true) {
                $this->reservations->holdUntil($reservation, $until);
            }

            $this->adjust($revision, RevisionAdjustmentKind::StockReserved, null, null, $reservation, ['sku' => $line->sku, 'quantity' => $line->quantity]);

            $previous = $entry['item'];
            $fromCentral = ! $reservation->isPartnerSourced();
            $suggested = $previous->suggested_unit_price ?? $this->priceRules->for($line->product, $package)->suggested;
            $suggested = $suggested?->isPositive() === true ? $suggested : null;
            $taxed = ! $line->tax->isZero();

            /** @var OrderItem $item */
            $item = $order->allItems()->create([
                'line_number' => $lineNumber,
                'product_id' => $line->product->id,
                'product_variant_id' => $line->variant?->id,
                'website_product_id' => $line->selection?->id,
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
                'calculated_wholesale_unit_price' => $fromCentral ? $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity) : null,
                'product_cost' => $fromCentral ? $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)->multipliedBy($line->quantity) : null,
                // The Product Base Price per unit, frozen at placement, carried
                // to the line that replaces it (D40).
                'platform_retained_amount' => $fromCentral && $suggested !== null ? $suggested->multipliedBy($line->quantity) : null,
                'suggested_unit_price' => $suggested,
                'tax_code' => $taxed ? $line->tax->code : null,
                'tax_rate_basis_points' => $taxed ? $line->tax->rateBasisPoints : null,
                'tax_mode' => $taxed ? $line->tax->mode->value : null,
                'stock_reservation_id' => $reservation->id,
                'introduced_by_revision_id' => $revision->id,
            ]);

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
    }

    /**
     * Hold a line's stock exactly as placement does: the Partner's own units,
     * or central stock when they have too few, for every account type.
     */
    protected function hold(BusinessAccount $account, WebsiteOrderLine $line, ReservationKind $kind, string $reference): StockReservation
    {
        try {
            try {
                return $this->reservations->reserveFromPartner($account, $line->product, $line->variant, $line->quantity, $kind, $reference);
            } catch (InventoryRefused) {
                return $this->reservations->reserve($line->product, $line->variant, $line->quantity, $kind, $reference, $account);
            }
        } catch (InventoryRefused) {
            throw new OrderRevisionRefused('insufficient_stock', __('orders.revision.refused.insufficient_stock', ['sku' => $line->sku, 'quantity' => $line->quantity]), 'lines');
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        }
    }

    /**
     * What the new total means for the money, decided before anything is
     * written — and refused when it cannot be followed safely.
     */
    protected function paymentConsequence(Order $order, Money $before, Money $after): RevisionPaymentConsequence
    {
        if ($before->equals($after)) {
            return RevisionPaymentConsequence::None;
        }

        $payment = $order->payment;

        if ($payment === null) {
            throw OrderRevisionRefused::because('payment_missing', 'lines');
        }

        if ($payment->isPartnerOwned()) {
            throw OrderRevisionRefused::because('partner_gateway', 'lines');
        }

        if ($payment->status === PaymentStatus::Draft) {
            if ($order->isCashOnDelivery()) {
                /** @var Website $website */
                $website = Website::query()->withManualChannel()->findOrFail($order->website_id);

                if (! $this->codTerms->allows($website, $after)) {
                    throw OrderRevisionRefused::because('cod_limit', 'lines');
                }

                return RevisionPaymentConsequence::CodAmountUpdated;
            }

            return RevisionPaymentConsequence::PaymentAmountUpdated;
        }

        if ($payment->status->isSettled()) {
            if ($before->lessThan($after)) {
                throw OrderRevisionRefused::because('paid_total_cannot_increase', 'lines');
            }

            $open = RefundRequest::query()
                ->where('payment_id', $payment->id)
                ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value])
                ->exists();

            if ($open) {
                throw OrderRevisionRefused::because('refund_open', 'lines');
            }

            return RevisionPaymentConsequence::RefundDue;
        }

        throw OrderRevisionRefused::because('payment_in_progress', 'lines');
    }

    protected function settleMoney(User $actor, Order $order, OrderRevision $revision, RevisionPaymentConsequence $consequence, WebsiteOrderQuote $quote, Money $before, Money $after): void
    {
        /** @var Payment $payment */
        $payment = Payment::query()->lockForUpdate()->findOrFail($order->payment_id);
        $difference = $before->lessThan($after) ? $after->minus($before) : $before->minus($after);
        $direction = $before->lessThan($after) ? OrderRevisionAdjustment::DIRECTION_IN : OrderRevisionAdjustment::DIRECTION_OUT;

        if ($consequence === RevisionPaymentConsequence::RefundDue) {
            /** @var RefundRequest $refund */
            $refund = RefundRequest::create([
                'payment_id' => $payment->id,
                'business_account_id' => $payment->business_account_id,
                'allocation_type' => AllocationType::WebsiteGoods,
                'amount' => $difference,
                'currency_code' => $difference->currency->value,
                'refundability' => Refundability::Always,
                'status' => RefundStatus::Requested,
                'reason' => sprintf('Order %s revised (revision %d): the total fell by %s.', $order->reference, $revision->revision_number, $difference->toDecimal()),
                'requested_by' => $actor->id,
            ]);

            DB::afterCommit(fn () => StaffQueue::RefundRequest->announce($refund));

            $this->adjust($revision, RevisionAdjustmentKind::RefundRequest, $difference, $direction, $refund, ['payment' => $payment->public_id]);

            return;
        }

        // Nobody has paid yet: the payment is re-recorded at the new total,
        // component by component, exactly as placement records it.
        $paymentQuote = WebsiteOrderPaymentQuote::fromQuote($quote);
        $payment->allocations()->delete();
        $payment->taxLines()->delete();

        foreach ($paymentQuote->paymentLines() as $index => $line) {
            /** @var QuoteLine $line */
            $payment->allocations()->create([
                'type' => $line->type,
                'currency_code' => $line->amount->currency->value,
                'amount' => $line->amount,
                'description' => $line->description,
                'sort_order' => $index,
            ]);
        }

        foreach ($paymentQuote->taxBreakdown()->charges as $charge) {
            $payment->taxLines()->create($charge->toPaymentLine());
        }

        $payment->forceFill(['amount' => $paymentQuote->total(), 'revenue' => $paymentQuote->revenue()])->save();

        if (! $payment->amount->equals($after)) {
            throw new InvalidArgumentException('An amended order payment must come to the order total.');
        }

        $this->adjust($revision, RevisionAdjustmentKind::PaymentAmountUpdated, $difference, $direction, $payment, [
            'payment' => $payment->public_id, 'before' => $before->toDecimal(), 'after' => $after->toDecimal(),
        ]);
    }

    /**
     * What the business may change itself (D68, amended 2026-12-13): only
     * before processing; the products, their prices and the discount only on a
     * cash-on-delivery storefront order, where nothing has been paid; and never
     * the delivery charge, which follows Banij's delivery rates.
     *
     * @throws OrderRevisionRefused
     */
    protected function assertAccountMay(Order $order, OrderAmendment $request): void
    {
        if (! ReviseOrderDetails::accountMayRevise($order)) {
            throw OrderRevisionRefused::because('account_window_closed');
        }

        if ($request->delivery !== null) {
            throw OrderRevisionRefused::because('account_delivery_staff_only', 'delivery');
        }

        if ($request->changesMoney()
            && (! in_array($order->source, [OrderSource::Website, OrderSource::Exchange], true) || ! $order->isCashOnDelivery())) {
            throw OrderRevisionRefused::because('account_lines_cod_only', 'lines');
        }
    }

    /**
     * A price or discount the business set itself stays inside Banij's pricing
     * rules for each product, exactly as placing the order holds it
     * ({@see PlaceWebsiteOrder}): never outside the product's selling bounds,
     * and a discount never takes a line under its minimum selling price.
     *
     * @param  array{website: Website, quote: WebsiteOrderQuote, entries: list<array{item: OrderItem|null, line: WebsiteOrderLine|null, change: RevisionLineChange|null, sku: string}>}  $plan
     *
     * @throws OrderRevisionRefused
     */
    protected function assertAccountPricesWithinRules(OrderAmendment $request, array $plan): void
    {
        $pricedByAccount = array_map(
            fn (array $line) => ($line['unit_price'] ?? null) !== null,
            $request->lines ?? [],
        );

        if (! in_array(true, $pricedByAccount, true) && $request->discount === null) {
            return;
        }

        $package = $this->entitlements->activePackage($plan['website']->businessAccount)?->package;

        foreach ($plan['quote']->lines as $position => $line) {
            $terms = $this->priceRules->for($line->product, $package);

            if (($pricedByAccount[$position] ?? false) && $terms->refusalFor($line->unitPrice) !== null) {
                throw new OrderRevisionRefused('account_price_outside_rules', __('orders.revision.refused.account_price_outside_rules', [
                    'sku' => $line->sku,
                    'minimum' => $terms->minimum?->format() ?? '—',
                    'maximum' => $terms->maximum?->format() ?? '—',
                ]), 'lines');
            }

            if ($request->discount !== null
                && $line->discount->isPositive()
                && $terms->minimum !== null
                && $line->subtotal->minus($line->discount)->lessThan($terms->minimum->multipliedBy($line->quantity))) {
                throw new OrderRevisionRefused('account_discount_below_minimum', __('orders.revision.refused.account_discount_below_minimum', [
                    'sku' => $line->sku,
                ]), 'discount');
            }
        }
    }

    /**
     * The discount on the order — given here, given when it was placed, or a
     * coupon's — stays within the business's profit on it as it would be after
     * the change (D144): the same rule placing it is held to. Asked on every
     * change of the goods, not only of the discount, because taking products off
     * leaves the same discount on fewer of them.
     *
     * @param  array{website: Website, quote: WebsiteOrderQuote, entries: list<array{item: OrderItem|null, line: WebsiteOrderLine|null, change: RevisionLineChange|null, sku: string}>}  $plan
     *
     * @throws OrderRevisionRefused
     */
    protected function assertAccountDiscountWithinMargin(Order $order, OrderAmendment $request, array $plan): void
    {
        if (! $plan['quote']->discount->isPositive()) {
            return;
        }

        $held = $order->items()->with('stockReservation')->whereNull('superseded_by_revision_id')->get()
            ->map(fn (OrderItem $item) => OrderLineReservation::current($item))
            ->filter(fn (?StockReservation $reservation) => $reservation?->isPartnerSourced() === true && $reservation->status === StockReservationStatus::Active);

        // The business changes the goods on cash-on-delivery orders only.
        if (! $this->margin->covers($plan['website'], $plan['quote'], 'cod', $held)) {
            throw OrderRevisionRefused::because('account_discount_above_margin', $request->discount !== null ? 'discount' : 'lines');
        }
    }

    /**
     * What Banij supplies never sells under its wholesale price on a line the
     * business changed or added (D144), whatever the change was: fewer units can
     * cost more each. Its own stock it prices freely.
     *
     * @throws OrderRevisionRefused
     */
    protected function assertAccountSellsAboveWholesale(Order $order, OrderRevision $revision): void
    {
        $below = OrderItem::query()
            ->where('order_id', $order->id)
            ->where('introduced_by_revision_id', $revision->id)
            ->whereNull('superseded_by_revision_id')
            ->whereNotNull('product_cost')
            ->get()
            ->first(fn (OrderItem $item) => $this->calculator->netSelling($item)->lessThan($item->product_cost ?? Money::zero($item->line_total->currency)));

        if ($below !== null) {
            throw new OrderRevisionRefused('account_line_below_wholesale', __('orders.revision.refused.account_line_below_wholesale', [
                'sku' => $below->sku,
                'wholesale' => $below->calculated_wholesale_unit_price?->format() ?? '',
            ]), 'lines');
        }
    }

    /**
     * A price or discount the business set itself never makes the order lose
     * money: its Storefront profit, worked out on the order as it now stands,
     * stays at zero or above. Products and quantities alone are held to the
     * wholesale price instead ({@see assertAccountSellsAboveWholesale()}).
     *
     * @throws OrderRevisionRefused
     */
    protected function assertAccountKeepsProfit(Order $order, OrderAmendment $request): void
    {
        $setsPrice = $request->discount !== null
            || collect($request->lines ?? [])->contains(fn (array $line) => ($line['unit_price'] ?? null) !== null);

        if (! $setsPrice || $order->source !== OrderSource::Website) {
            return;
        }

        $changed = Order::query()->findOrFail($order->id);
        $profit = $this->calculator->totals($changed, $this->calculator->lines($changed))['profit'];

        if ($profit !== null && $profit->isNegative()) {
            throw OrderRevisionRefused::because('account_price_below_cost', 'lines');
        }
    }

    /**
     * What the editor shows: the lines, the totals, the money, the stock and
     * the Partner's profit — all as the server worked them out.
     *
     * @return array<string, mixed>
     */
    protected function summary(OrderRevision $revision, Order $order): array
    {
        $profit = null;

        if ($order->source === OrderSource::Website) {
            $order->unsetRelation('items');
            $totals = $this->calculator->totals($order, $this->calculator->lines($order));

            $profit = [
                'net_selling' => $totals['selling']->jsonSerialize(),
                'product_base_price' => $totals['cost']?->jsonSerialize(),
                // The Partner's own units: already paid for, reported, never charged (formula 4).
                'prepaid_cost' => $totals['prepaid_cost']->jsonSerialize(),
                'delivery_charge' => $totals['delivery']->jsonSerialize(),
                // The Platform fee the order is under (D140); one paid online before it has none.
                'platform_fee' => $totals['platform_fee_percent'] === null ? null : $totals['platform_fee']->jsonSerialize(),
                'platform_fee_percent' => $totals['platform_fee_percent'] === null ? null : PlatformFeeRates::shown($totals['platform_fee_percent']),
                'gateway_fee' => $totals['gateway_fee']->jsonSerialize(),
                'partner_profit' => $totals['profit']?->jsonSerialize(),
                'banij_receivable' => $totals['banij_receivable']?->jsonSerialize(),
                'unproven' => $totals['profit'] === null,
                'negative' => $totals['profit']?->isNegative() === true,
            ];
        }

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
                'tax' => $order->tax->jsonSerialize(),
                'total' => $order->total->jsonSerialize(),
                'total_before' => $revision->total_before->jsonSerialize(),
                'difference' => $revision->total_difference->jsonSerialize(),
            ],
            'sections' => $revision->sections,
            'payment_consequence' => $revision->payment_consequence->value,
            'payment_consequence_label' => $revision->payment_consequence->label(),
            'stock' => $revision->stock_difference,
            'profit' => $profit,
        ];
    }
}
