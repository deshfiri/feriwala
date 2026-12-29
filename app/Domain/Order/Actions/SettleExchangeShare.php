<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\CodFeeRate;
use App\Domain\Order\Data\ExchangeSplit;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\ReturnChargeKind;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Enums\ReturnParty;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Queries\ReturnRefundAmount;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Order\Queries\UnitsBack;
use App\Domain\PlatformFee\Actions\RecordOrderPlatformFee;
use App\Domain\PlatformFee\Actions\SettlePlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Models\Website;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An exchange's price difference, settled like a sale (D35, amended
 * 2027-01-16, Project Owner).
 *
 * **The original sale stands.** The customer kept a product — swapped, not
 * refunded — so the original order's profit is untouched
 * ({@see StorefrontProfitCalculator::returnedOnCases()}). The difference is
 * settled the way a Storefront sale is: Banij takes its charges first, and what
 * is left is the Partner's:
 *
 *   share = the goods difference, without tax (it belongs to neither side)
 *         − Banij's extra wholesale cost: the replacement units' wholesale less
 *           the returned units', on the profit's own cost rules (central stock,
 *           or the Partner's own cost lots)
 *         − the Platform fee of the order it replaces (D140): that order's rate on
 *           the price difference, without tax, up or down, as though the customer had
 *           bought this product to begin with
 *         − on an order paid before the Platform fee, the COD fee on the cash the
 *           courier actually collected (COD) instead
 *         − the gateway fee, when the Partner covers it on the storefront (online)
 *         − any COD shortfall: what was due less what was collected.
 *
 * The delivery the customer paid is Banij's: it is never in the goods. When the
 * shop collected the difference itself, Banij received nothing, and the Partner
 * is charged Banij's part instead: its extra wholesale cost, the Platform fee and
 * any delivery the customer paid. A same-product swap is the goods already sold:
 * nothing.
 *
 * Worked out when the replacement is delivered — on what the customer kept, when
 * they kept only part — held for 24 hours, and worked out again under the case's
 * lock before it is posted: credited to the Partner's withdrawable money when
 * positive; when negative, charged to the wallet as a case charge of its own,
 * owed when the wallet cannot cover it and collected later like every other
 * Partner charge ({@see RecoverOutstandingCharges}). It is held back while the
 * replacement is not delivered and kept (the blockers a Storefront profit
 * uses), and a share whose cost cannot be proven waits, visibly, for a person.
 *
 * Once: posted under one key per case, and a case posted is left alone.
 */
class SettleExchangeShare
{
    public const HOLD_HOURS = 24;

    /** Worked out and held: posted when the 24 hours end. */
    public const HOLDING = 'holding';

    /** A wholesale price it rests on is unknown: it waits for a person, never guessed. */
    public const REVIEW = 'review';

    /** The replacement is not delivered and kept, or not paid for yet: nothing is posted. */
    public const BLOCKED = 'blocked';

    /** Posting failed for a technical reason: tried again once an hour. */
    public const FAILED = 'failed';

    /** Nothing to share: a same-product swap, an exchange from before shares, or a share of nothing. */
    public const NONE = 'none';

    public const CREDITED = 'credited';

    public const CHARGED = 'charged';

    /** Charged, but the wallet could not cover it: owed, and collected when it can. */
    public const OWED = 'owed';

    public const POSTED = [self::CREDITED, self::CHARGED, self::OWED];

    public const RETRY_MINUTES = 60;

    protected const BATCH = 200;

    public function __construct(
        protected DatabaseManager $database,
        protected WalletService $wallet,
        protected OpenWallet $wallets,
        protected PostReturnCharge $charges,
        protected StorefrontProfitCalculator $calculator,
        protected SettleStorefrontProfit $profits,
        protected ReturnRefundAmount $values,
        protected PartnerStockCostLots $lots,
        protected PaymentGatewayFee $gatewayFee,
        protected SettlePlatformFee $platformFees,
        protected RecordOrderPlatformFee $platformFeeRecords,
        protected PlatformFeeTerms $platformFeeTerms,
        protected RecordAuditLog $audit,
        protected LogManager $log,
    ) {}

    /**
     * The replacement's delivery moved, inside that move's transaction.
     * Delivered or partly delivered, its cash on delivery is collected — the
     * courier hands the parcel over only against it. Whatever the move, the
     * share is brought up to date once it commits, when a delivery outcome
     * written with it can be read. Never fails the move: the sweep catches up.
     */
    public function deliveryMoved(Order $order, OrderDeliveryStatus $to): void
    {
        if ($order->source !== OrderSource::Exchange || $order->exchange_return_id === null) {
            return;
        }

        $caseId = $order->exchange_return_id;

        if (in_array($to, [OrderDeliveryStatus::Delivered, OrderDeliveryStatus::PartiallyDelivered], true)) {
            /** @var OrderReturn|null $case */
            $case = OrderReturn::query()->lockForUpdate()->find($caseId);

            if ($case !== null
                && $case->exchange_difference_state === 'collection_pending'
                && $case->exchange_payment_method === ExchangePaymentMethod::Cod) {
                $case->forceFill(['exchange_difference_state' => 'collected', 'exchange_collected_by' => 'courier'])->save();
            }
        }

        DB::afterCommit(function () use ($caseId): void {
            try {
                $this->settle($caseId);
            } catch (Throwable $throwable) {
                $this->log->channel('wallet')->error('An exchange share could not be brought up to date', [
                    'case' => $caseId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        });
    }

    /**
     * Work one case's share out from its facts and decide where it stands.
     * Posts nothing; a share already posted is left alone.
     */
    public function settle(int $caseId): ?OrderReturn
    {
        return $this->database->transaction(function () use ($caseId): ?OrderReturn {
            /** @var OrderReturn|null $case */
            $case = OrderReturn::query()->lockForUpdate()->find($caseId);

            if ($case === null || ! $case->isExchange() || $case->exchange_order_id === null
                || in_array($case->exchange_share_status, self::POSTED, true)) {
                return $case;
            }

            $this->refresh($case);

            return $case;
        });
    }

    /**
     * The minute sweep:
     *
     *   1. posts every share whose hold has ended, each worked out once more
     *      under its lock;
     *   2. looks again at every share held back or waiting for review, so one
     *      whose replacement is kept again, whose payment arrived or whose cost
     *      is now known goes back to holding — and is posted if its hold ended;
     *   3. tries a technical failure again, once an hour;
     *   4. catches up a delivered replacement whose after-commit update failed.
     *
     * A share the wallet could not cover is not retried here: it is an owed case
     * charge, collected by {@see RecoverOutstandingCharges}.
     *
     * @return int how many shares were posted
     */
    public function releaseDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $posted = 0;

        OrderReturn::query()
            ->where('exchange_share_status', self::HOLDING)
            ->where('exchange_share_release_at', '<=', $now)
            ->orderBy('exchange_share_release_at')
            ->limit(self::BATCH)
            ->pluck('id')
            ->each(function (int $id) use ($now, &$posted): void {
                $posted += $this->release($id, $now) ? 1 : 0;
            });

        OrderReturn::query()
            ->whereIn('exchange_share_status', [self::BLOCKED, self::REVIEW])
            ->orderBy('updated_at')
            ->limit(self::BATCH)
            ->pluck('id')
            ->each(function (int $id) use ($now, &$posted): void {
                $this->quietly($id, function () use ($id, $now, &$posted): void {
                    $case = $this->settle($id);

                    if ($case?->exchange_share_status === self::HOLDING && $case->exchange_share_release_at?->lessThanOrEqualTo($now) === true) {
                        $posted += $this->release($id, $now) ? 1 : 0;
                    }
                });
            });

        OrderReturn::query()
            ->where('exchange_share_status', self::FAILED)
            ->where('updated_at', '<=', $now->subMinutes(self::RETRY_MINUTES))
            ->orderBy('updated_at')
            ->limit(self::BATCH)
            ->pluck('id')
            ->each(function (int $id) use ($now, &$posted): void {
                $posted += $this->release($id, $now) ? 1 : 0;
            });

        OrderReturn::query()
            ->where('case_type', ReturnCaseType::Exchange->value)
            ->whereNull('exchange_share_status')
            ->whereIn('exchange_order_id', Order::query()->select('id')
                ->where('source', OrderSource::Exchange->value)
                ->whereIn('delivery_status', [OrderDeliveryStatus::Delivered->value, OrderDeliveryStatus::PartiallyDelivered->value]))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->pluck('id')
            ->each(fn (int $id) => $this->quietly($id, fn () => $this->settle($id)));

        return $posted;
    }

    /**
     * The replacement came back after delivery (decided 2026-12-14, Project Owner):
     * like a normal return. The original sale is undone for those units
     * ({@see UnitsBack}) and the exchange's share is worked out again on what the
     * customer still has. A share not yet posted simply follows; one already
     * credited is taken back for the units that came back — as a charge on the
     * Partner, owed when the wallet cannot cover it — and one already charged is
     * given back once every replacement unit is back. Once per count of units.
     */
    public function replacementCameBack(int $caseId): void
    {
        $this->database->transaction(function () use ($caseId): void {
            /** @var OrderReturn|null $case */
            $case = OrderReturn::query()->with(['businessAccount', 'charges'])->lockForUpdate()->find($caseId);

            if ($case === null || ! $case->isExchange() || $case->exchange_order_id === null || $case->exchange_share_status === null) {
                return;
            }

            if (! in_array($case->exchange_share_status, self::POSTED, true)) {
                $this->refresh($case);

                return;
            }

            /** @var Order $replacement */
            $replacement = Order::query()->with('items')->findOrFail($case->exchange_order_id);
            $back = UnitsBack::forItems($replacement->items->pluck('id'));
            $unitsBack = array_sum($back);

            if ($unitsBack === 0) {
                return;
            }

            $currency = Currency::from($case->currency_code);
            $breakdown = $case->exchange_share_breakdown ?? [];
            /** @var Money $posted */
            $posted = $case->exchange_partner_share;
            $allBack = $unitsBack >= (int) $replacement->items->sum('quantity');

            if ($posted->isPositive()) {
                $figures = $this->figures($case, $replacement);
                $stands = $figures['share'];

                if ($stands === null) {
                    $this->flagForReview($case, $unitsBack);

                    return;
                }

                $takenBack = is_string($breakdown['taken_back'] ?? null) ? Money::fromDecimal($breakdown['taken_back'], $currency) : Money::zero($currency);
                $due = $posted->minus($stands->isPositive() ? $stands : Money::zero($currency))->minus($takenBack);

                if ($allBack) {
                    $due = $posted->minus($takenBack);
                }

                if (! $due->isPositive()) {
                    return;
                }

                $charge = $this->charges->handle(
                    case: $case,
                    kind: ReturnChargeKind::ExchangeShare,
                    amount: $due,
                    bearer: ReturnParty::Partner,
                    reason: __('cases.exchange_share.taken_back_reason', ['reference' => $case->reference]),
                    subject: 'came-back-'.$unitsBack,
                );

                $this->followWithPlatformFee($case, $allBack ? [] : $figures['breakdown'], PlatformFeeEntry::RETURNED, $charge?->wallet_transaction_id);
                $case->forceFill(['exchange_share_breakdown' => [...$breakdown, 'taken_back' => $takenBack->plus($due)->toDecimal()]])->save();
                $this->auditCameBack($case, $unitsBack, 'taken_back', $due);

                return;
            }

            // A share that was a charge on the Partner: given back once nothing of the swap stands.
            if (! $allBack || isset($breakdown['given_back'])) {
                if (! $allBack) {
                    $this->flagForReview($case, $unitsBack);
                }

                return;
            }

            $given = Money::zero($currency);

            foreach ($case->charges as $charge) {
                if ($charge->kind === ReturnChargeKind::ExchangeShare && ! $charge->isReversal()
                    && app(ReverseReturnCharge::class)->handle($charge, (string) __('cases.exchange_share.given_back_reason', ['reference' => $case->reference])) !== null) {
                    $given = $given->plus($charge->amount);
                }
            }

            $this->followWithPlatformFee($case, [], PlatformFeeEntry::RETURNED);
            $case->forceFill(['exchange_share_breakdown' => [...$breakdown, 'given_back' => $given->toDecimal()]])->save();
            $this->auditCameBack($case, $unitsBack, 'given_back', $given);
        });
    }

    /**
     * What the customer kept of a partly delivered replacement was recorded (D74). A
     * share not yet posted is worked out on it. One posted before anybody counted was
     * worked out on the whole replacement: what it was credited beyond the count is
     * taken back, as a charge on the Partner, owed when the wallet cannot cover it, and
     * so is a loss left by paying less than the rest cost. A share that was a charge,
     * or that turns out to be worth more, is left for Finance.
     */
    public function counted(int $caseId): void
    {
        $this->database->transaction(function () use ($caseId): void {
            /** @var OrderReturn|null $case */
            $case = OrderReturn::query()->with(['businessAccount', 'charges'])->lockForUpdate()->find($caseId);

            if ($case === null || ! $case->isExchange() || $case->exchange_order_id === null) {
                return;
            }

            if (! in_array($case->exchange_share_status, self::POSTED, true)) {
                $this->refresh($case);

                return;
            }

            /** @var Order $replacement */
            $replacement = Order::query()->with('items')->findOrFail($case->exchange_order_id);
            $currency = Currency::from($case->currency_code);
            /** @var Money $posted */
            $posted = $case->exchange_partner_share;
            $figures = $this->figures($case, $replacement);
            $stands = $figures['share'];
            $outcome = OrderDeliveryOutcome::currentFor($replacement);
            $notKept = array_sum($outcome?->returnedQuantities($replacement) ?? []);

            if ($stands === null || ! $posted->isPositive() || $stands->greaterThan($posted)) {
                if ($stands?->equals($posted) !== true) {
                    $this->flagForReview($case, $notKept);
                }

                return;
            }

            $breakdown = $case->exchange_share_breakdown ?? [];
            $takenBack = is_string($breakdown['taken_back'] ?? null) ? Money::fromDecimal($breakdown['taken_back'], $currency) : Money::zero($currency);
            $due = $posted->minus($stands->isPositive() ? $stands : Money::zero($currency))->minus($takenBack);
            $reason = __('cases.exchange_share.counted_reason', ['reference' => $case->reference]);

            // Owed as it would have been in time (D65), and only for what was not paid: a
            // wholesale price raised since never makes a Partner owe.
            if ($stands->isNegative() && $outcome?->hasApprovedCodAdjustment() === true) {
                $this->charges->handle(
                    case: $case,
                    kind: ReturnChargeKind::ExchangeShare,
                    amount: $stands->negated(),
                    bearer: ReturnParty::Partner,
                    reason: $reason,
                    subject: 'counted-loss',
                );
            }

            if (! $due->isPositive()) {
                return;
            }

            $charge = $this->charges->handle(
                case: $case,
                kind: ReturnChargeKind::ExchangeShare,
                amount: $due,
                bearer: ReturnParty::Partner,
                reason: $reason,
                subject: 'counted',
            );

            $this->followWithPlatformFee($case, $figures['breakdown'], PlatformFeeEntry::RETURNED, $charge?->wallet_transaction_id);

            $case->forceFill(['exchange_share_breakdown' => [...$breakdown, 'taken_back' => $takenBack->plus($due)->toDecimal()]])->save();
            $this->auditCameBack($case, $notKept, 'taken_back', $due);
        });
    }

    protected function flagForReview(OrderReturn $case, int $unitsBack): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_share_came_back_review',
            actorType: 'system',
            auditableType: OrderReturn::class,
            auditableId: $case->id,
            after: ['reference' => $case->reference, 'units_back' => $unitsBack, 'share' => $case->exchange_partner_share?->toDecimal()],
            reason: 'The customer no longer has all of the replacement, or paid less for it, after the exchange share was posted: Finance settles what is left.',
            accountId: $case->business_account_id,
            module: 'return',
            isSensitive: true,
        ));
    }

    protected function auditCameBack(OrderReturn $case, int $unitsBack, string $what, Money $amount): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_share_'.$what,
            actorType: 'system',
            auditableType: OrderReturn::class,
            auditableId: $case->id,
            after: ['reference' => $case->reference, 'units_back' => $unitsBack, 'amount' => $amount->toDecimal()],
            accountId: $case->business_account_id,
            module: 'return',
        ));
    }

    /**
     * The sweep's step for one case: post its share if the hold has ended and,
     * worked out again now, nothing holds it back. A technical failure is
     * recorded on the case and tried again an hour later.
     */
    public function release(int $caseId, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        try {
            return $this->database->transaction(function () use ($caseId, $now): bool {
                /** @var OrderReturn|null $case */
                $case = OrderReturn::query()->with('businessAccount')->lockForUpdate()->find($caseId);

                if ($case === null || ! in_array($case->exchange_share_status, [self::HOLDING, self::FAILED], true)) {
                    return false;
                }

                // A retry is a hold that has ended, worked out again like any other.
                $case->exchange_share_status = self::HOLDING;

                $this->refresh($case);

                if ($case->exchange_share_status !== self::HOLDING
                    || $case->exchange_share_release_at === null
                    || $case->exchange_share_release_at->greaterThan($now)) {
                    return false;
                }

                $this->post($case);

                return true;
            });
        } catch (Throwable $throwable) {
            $this->fail($caseId, $throwable);

            return false;
        }
    }

    /**
     * The exchange's figures, worked out from the case, the replacement and the
     * order it replaces — never from a figure a client sent. Posts nothing.
     *
     * @return array{share: Money|null, unproven: string|null, awaiting: string|null, breakdown: array<string, mixed>}
     */
    public function figures(OrderReturn $case, Order $replacement): array
    {
        $currency = Currency::from($case->currency_code);
        $zero = Money::zero($currency);
        $replacement->loadMissing(['items.stockReservation', 'items.product', 'items.variant']);

        // A partial delivery (D65): the share is on what the customer kept.
        $outcome = OrderDeliveryOutcome::currentFor($replacement);
        $notKept = $outcome?->returnedQuantities($replacement) ?? [];

        // A replacement that came back later is no longer kept either (decided 2026-12-14).
        foreach (UnitsBack::forItems($replacement->items->pluck('id')) as $itemId => $units) {
            $notKept[$itemId] = ($notKept[$itemId] ?? 0) + $units;
        }
        $replacementCosts = collect($this->calculator->lines($replacement, $notKept))->keyBy(fn (array $line) => $line['item']->id);

        $goods = $tax = $replacementWholesale = $returnedWholesale = $zero;
        $unproven = null;
        $lines = [];

        foreach ($replacement->items as $line) {
            /** @var OrderItem|null $original */
            $original = $line->replaces_order_item_id === null
                ? null
                : OrderItem::query()->with(['order', 'stockReservation', 'product', 'variant'])->find($line->replaces_order_item_id);
            $kept = $line->quantity - min($line->quantity, $notKept[$line->id] ?? 0);

            // The same product, in any variation, is the goods already sold: no difference at all.
            if ($original === null || $kept === 0 || $line->product_id === $original->product_id) {
                continue;
            }

            $units = $line->quantity;
            $replacementGoods = $this->lots->share($line->line_subtotal->minus($line->tax_included), $units, 0, $kept);
            $replacementTax = $this->lots->share($line->tax->plus($line->tax_included), $units, 0, $kept);
            // What the returned units were worth to the customer, exactly as the exchange priced them.
            $credit = $this->lots->share($this->values->valueOf($original, $units), $units, 0, $kept);
            $returnedTax = $this->lots->share($original->tax->plus($original->tax_included), $original->quantity, 0, $kept);

            $lineGoods = $replacementGoods->minus($credit->minus($returnedTax));
            $lineTax = $replacementTax->minus($returnedTax);
            $goods = $goods->plus($lineGoods);
            $tax = $tax->plus($lineTax);

            $sent = $replacementCosts->get($line->id);
            $sentCost = $sent['cost'] ?? null;
            [$backCost, $backUnproven] = $this->calculator->costOfUnits($original->order, $original, $kept);

            if ($sentCost === null || $backCost === null) {
                $unproven ??= $sentCost === null ? ($sent['unproven'] ?? 'cost_unproven') : $backUnproven;
            } else {
                $replacementWholesale = $replacementWholesale->plus($sentCost);
                $returnedWholesale = $returnedWholesale->plus($backCost);
            }

            $lines[] = [
                'line' => $line->public_id,
                'sku' => $line->sku,
                'replaces' => $original->sku,
                'kept' => $kept,
                'goods_difference' => $lineGoods->toDecimal(),
                'tax_difference' => $lineTax->toDecimal(),
                'replacement_wholesale' => $sentCost?->toDecimal(),
                'returned_wholesale' => $backCost?->toDecimal(),
            ];
        }

        $price = $goods->plus($tax);
        $delivery = $case->exchange_delivery_charge ?? $zero;
        $customerDelivery = $case->exchange_delivery_bearer === ExchangeDeliveryBearer::Customer ? $delivery : $zero;
        $extra = $replacementWholesale->minus($returnedWholesale);

        // What the customer owes for what they kept: the case's own figure, or worked out again for a partial delivery.
        $due = $notKept === []
            ? ($case->exchange_customer_due ?? $zero)
            : ExchangeSplit::from(
                $price->isPositive() ? $price : $zero,
                $price->isNegative() ? $price->negated() : $zero,
                $delivery,
                $case->exchange_delivery_bearer,
            )->customerDue;

        [$collector, $awaiting] = $this->collector($case);
        $platformFeePercent = $this->platformFeePercent($case);
        $collected = null;
        $shortfall = $codCharge = $fee = $banijPart = $zero;
        $codPercent = $feePercent = null;

        if ($collector === 'courier') {
            $collected = $this->courierCollected($replacement, $outcome, $due);
            $counted = $collected->greaterThan($due) ? $due : $collected;
            $shortfall = $due->minus($counted);

            // The first order was paid before the Platform fee: its own COD fee, on the cash
            // collected without the tax in it, as on its sale.
            if ($platformFeePercent === null) {
                $base = $counted->minus($tax->isPositive() ? $tax : $zero);
                $frozenCod = $case->exchange_share_breakdown['cod_charge_percent'] ?? null;
                $codPercent = is_string($frozenCod) ? $frozenCod : app(CodFeeRate::class)->forOrder($case->originalOrder()->firstOrFail());
                $codCharge = app(CodFeeRate::class)->charge($base->isPositive() ? $base : $zero, $codPercent);
            }
        } elseif ($collector === 'gateway') {
            $payment = $replacement->gatewayPayment();
            $collected = $payment !== null && $payment->status->isSettled() ? $payment->amount : $due;
            $counted = $collected->greaterThan($due) ? $due : $collected;
            $shortfall = $due->minus($counted);

            // The Partner covers Banij's gateway fee unless their storefront passes it to its customers (D54).
            $website = $replacement->website_id === null ? null : Website::query()->withManualChannel()->find($replacement->website_id);

            if ($website !== null && ! PaymentGatewayFee::customerPays($website)) {
                $frozen = $case->exchange_share_breakdown['gateway_fee_percent'] ?? null;
                $feePercent = is_string($frozen) ? $frozen : $this->gatewayFee->percent();
                $fee = $counted->isPositive() ? $counted->percentage($feePercent) : $zero;
            }
        }

        // What was let off at the door comes off the products, as on a sale. Below zero when
        // the replacement costs less: that part of the first order's fee is given back.
        $feeProducts = $platformFeePercent === null || $lines === [] ? $zero : $goods->minus($shortfall);
        $platformFee = $platformFeePercent === null ? $zero : $feeProducts->percentage($platformFeePercent);

        if ($collector === 'shop') {
            // Banij never had the money: what is Banij's is owed to it.
            $banijPart = $extra->plus($customerDelivery)->plus($platformFee);
        }

        // An exchange made before the difference was shared is settled as it was then.
        $legacy = $case->exchange_customer_due === null;
        $share = match (true) {
            $legacy || $lines === [] => $zero,
            $unproven !== null => null,
            $collector === 'shop' => $banijPart->negated(),
            default => $goods->minus($extra)->minus($platformFee)->minus($codCharge)->minus($fee)->minus($shortfall),
        };

        return [
            'share' => $share,
            'unproven' => $unproven,
            'awaiting' => $legacy ? null : $awaiting,
            'breakdown' => [
                'collected_by' => $collector,
                'partial' => $notKept !== [],
                'price_difference' => $price->toDecimal(),
                'goods_difference' => $goods->toDecimal(),
                'tax_difference' => $tax->toDecimal(),
                'replacement_wholesale' => $unproven === null ? $replacementWholesale->toDecimal() : null,
                'returned_wholesale' => $unproven === null ? $returnedWholesale->toDecimal() : null,
                'extra_wholesale' => $unproven === null ? $extra->toDecimal() : null,
                'customer_delivery' => $customerDelivery->toDecimal(),
                'due' => $due->toDecimal(),
                'collected' => $collected?->toDecimal(),
                'cod_shortfall' => $shortfall->toDecimal(),
                'platform_fee_percent' => $platformFeePercent,
                'platform_fee_products' => $feeProducts->toDecimal(),
                'platform_fee' => $platformFee->toDecimal(),
                'cod_charge_percent' => $codPercent,
                'cod_charge' => $codCharge->toDecimal(),
                'gateway_fee_percent' => $feePercent,
                'gateway_fee' => $fee->toDecimal(),
                'banij_part' => $collector === 'shop' && $unproven === null ? $banijPart->toDecimal() : null,
                'share' => $share?->toDecimal(),
                'legacy' => $legacy,
                'lines' => $lines,
            ],
        ];
    }

    /**
     * What the cash on delivery of a replacement is (D35, amended 2027-01-16):
     * what its customer owes for what they keep — nothing when they pay online
     * or the shop collected it. Null for an order that is not a replacement.
     *
     * @param  array<int, int>  $notKept  a partial delivery's units not kept, by line id
     */
    public function codDue(Order $replacement, array $notKept = []): ?Money
    {
        if ($replacement->source !== OrderSource::Exchange || $replacement->exchange_return_id === null) {
            return null;
        }

        /** @var OrderReturn|null $case */
        $case = OrderReturn::query()->find($replacement->exchange_return_id);
        $zero = Money::zero(Currency::from($replacement->currency_code));

        if ($case === null || $case->exchange_payment_method !== ExchangePaymentMethod::Cod
            || in_array($case->exchange_collected_by, ['gateway', 'shop'], true)) {
            return $zero;
        }

        if ($notKept === []) {
            return $case->exchange_customer_due ?? $zero;
        }

        $price = $zero;

        foreach ($replacement->items as $line) {
            $kept = $line->quantity - min($line->quantity, $notKept[$line->id] ?? 0);
            /** @var OrderItem|null $original */
            $original = $line->replaces_order_item_id === null ? null : OrderItem::query()->find($line->replaces_order_item_id);

            if ($original === null || $kept === 0 || $line->product_id === $original->product_id) {
                continue;
            }

            $price = $price
                ->plus($this->lots->share($line->line_subtotal->plus($line->tax), $line->quantity, 0, $kept))
                ->minus($this->lots->share($this->values->valueOf($original, $line->quantity), $line->quantity, 0, $kept));
        }

        return ExchangeSplit::from(
            $price->isPositive() ? $price : $zero,
            $price->isNegative() ? $price->negated() : $zero,
            $case->exchange_delivery_charge ?? $zero,
            $case->exchange_delivery_bearer,
        )->customerDue;
    }

    /**
     * What keeps a share from being posted now: the replacement is no longer
     * delivered and kept — the blockers a Storefront profit uses — or a refund
     * of its exchange payment is open.
     */
    public function blocker(Order $replacement): ?string
    {
        if (! in_array($replacement->delivery_status, [OrderDeliveryStatus::Delivered, OrderDeliveryStatus::PartiallyDelivered], true)) {
            return 'delivery_reversed';
        }

        if (($blocker = $this->profits->blocker($replacement)) !== null) {
            return $blocker;
        }

        $payment = $replacement->gatewayPayment();

        if ($payment !== null && RefundRequest::query()
            ->where('payment_id', $payment->id)
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->exists()) {
            return 'refund_open';
        }

        return null;
    }

    /**
     * Who took what the customer paid, and — when nobody has yet — what the
     * share waits for.
     *
     * @return array{0: string|null, 1: string|null} courier, gateway, shop or nobody; and why it waits
     */
    protected function collector(OrderReturn $case): array
    {
        if ($case->exchange_collected_by !== null) {
            return [$case->exchange_collected_by, null];
        }

        $online = $case->exchange_payment_method === ExchangePaymentMethod::Online;

        return match ($case->exchange_difference_state) {
            'collected' => [$online ? 'gateway' : 'courier', null],
            // Cash on delivery is collected with the parcel; online, the replacement should not have gone.
            'collection_pending' => $online ? [null, 'awaiting_payment'] : ['courier', null],
            default => [null, null],
        };
    }

    /**
     * What the courier actually collected: the delivery outcome staff recorded,
     * else what the parcel was booked to collect, else what was due.
     */
    protected function courierCollected(Order $replacement, ?OrderDeliveryOutcome $outcome, Money $due): Money
    {
        if ($outcome !== null
            && in_array($outcome->outcome, [DeliveryOutcome::Delivered, DeliveryOutcome::PartiallyDelivered], true)
            && $outcome->collected_cod_amount !== null) {
            return $outcome->collected_cod_amount;
        }

        /** @var Shipment|null $parcel */
        $parcel = Shipment::query()
            ->where('order_id', $replacement->id)
            ->where('status', '!=', OrderCourierStatus::Cancelled->value)
            ->latest('id')
            ->first();

        return $parcel->cod_amount ?? $due;
    }

    /**
     * Work the figures out again and decide where the share stands. Posts
     * nothing. The hold ends 24 hours after the replacement was first
     * delivered; a later block or review does not move it.
     */
    protected function refresh(OrderReturn $case): void
    {
        /** @var Order|null $replacement */
        $replacement = Order::query()->find($case->exchange_order_id);
        $deliveredAt = $replacement === null ? null : $this->deliveredAt($replacement);

        if ($replacement === null || $deliveredAt === null) {
            return;
        }

        $before = $case->getOriginal('exchange_share_status');
        $figures = $this->figures($case, $replacement);
        $blocker = $this->blocker($replacement);

        [$status, $reason] = match (true) {
            $figures['share']?->isZero() === true && $figures['awaiting'] === null => [self::NONE, $figures['breakdown']['legacy'] ? 'before_shares' : null],
            $blocker !== null => [self::BLOCKED, $blocker],
            // The courier says part of it was kept, and nobody has recorded which (D74).
            OrderDeliveryOutcome::awaitsCount($replacement) => [self::BLOCKED, 'kept_not_recorded'],
            $figures['awaiting'] !== null => [self::BLOCKED, $figures['awaiting']],
            $figures['share'] === null => [self::REVIEW, $figures['unproven']],
            default => [self::HOLDING, null],
        };

        // A technical failure waits for its hourly retry, unless its facts have since ruled the posting out.
        if ($case->exchange_share_status === self::FAILED && $status === self::HOLDING) {
            [$status, $reason] = [self::FAILED, $case->exchange_share_reason];
        }

        $case->forceFill([
            'exchange_partner_share' => $figures['share'],
            'exchange_share_status' => $status,
            'exchange_share_reason' => $reason,
            'exchange_share_breakdown' => $figures['breakdown'],
            'exchange_share_release_at' => $status === self::NONE ? null : $deliveredAt->addHours(self::HOLD_HOURS),
        ])->save();

        // Nothing left to post once its fee is off: the fee is taken all the same, until
        // the share comes to something again.
        if (in_array($status, [self::NONE, self::HOLDING], true)) {
            $this->followWithPlatformFee($case, $status === self::NONE ? $figures['breakdown'] : [], PlatformFeeEntry::EXCHANGED);
        }

        if ($status === $before) {
            return;
        }

        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_share_'.$status,
            actorType: 'system',
            auditableType: OrderReturn::class,
            auditableId: $case->id,
            before: ['status' => $before],
            after: [
                'reference' => $case->reference,
                'status' => $status,
                'reason' => $reason,
                'share' => $figures['share']?->toDecimal(),
                'release_at' => $case->exchange_share_release_at?->toIso8601String(),
                'breakdown' => $figures['breakdown'],
            ],
            accountId: $case->business_account_id,
            module: 'return',
            isSensitive: $status === self::REVIEW,
        ));

        if ($status === self::REVIEW) {
            $this->log->channel('wallet')->warning('An exchange share waits for review: a wholesale price it rests on is unknown', [
                'case' => $case->reference,
                'reason' => $reason,
            ]);
        }
    }

    /** When the replacement first reached its customer: delivered, or partly delivered (D65). */
    protected function deliveredAt(Order $replacement): ?CarbonImmutable
    {
        $at = OrderDeliveryStatusChange::query()
            ->where('order_id', $replacement->id)
            ->whereIn('new_status', [OrderDeliveryStatus::Delivered->value, OrderDeliveryStatus::PartiallyDelivered->value])
            ->orderBy('changed_at')
            ->orderBy('id')
            ->value('changed_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /**
     * Post a share whose hold has ended: a credit of withdrawable money, or a
     * case charge on the Partner — deducted, or owed when the wallet cannot
     * cover it. Once, under the case's own keys.
     */
    protected function post(OrderReturn $case): void
    {
        /** @var Money $share */
        $share = $case->exchange_partner_share;

        if ($share->isPositive()) {
            $transaction = $this->wallet->credit(
                $this->wallets->handle($case->businessAccount, Currency::from($case->currency_code)),
                LedgerTransactionType::SalesCredit,
                $share,
                new PostingContext(
                    source: 'exchange_share',
                    description: __('cases.exchange_share.ledger', ['reference' => $case->reference]),
                    idempotencyKey: 'exchange-share:'.$case->public_id,
                ),
                BalanceType::Withdrawable,
            );

            [$status, $transactionId] = [self::CREDITED, $transaction->id];
        } else {
            $shop = ($case->exchange_share_breakdown['collected_by'] ?? null) === 'shop';
            $charge = $this->charges->handle(
                case: $case,
                kind: ReturnChargeKind::ExchangeShare,
                amount: $share->negated(),
                bearer: ReturnParty::Partner,
                reason: __($shop ? 'cases.exchange_share.charge_reason_shop' : 'cases.exchange_share.charge_reason', ['reference' => $case->reference]),
            );

            [$status, $transactionId] = $charge?->status === ReturnChargeStatus::Outstanding
                ? [self::OWED, null]
                : [self::CHARGED, $charge?->wallet_transaction_id];
        }

        $case->forceFill([
            'exchange_share_status' => $status,
            'exchange_share_reason' => null,
            'exchange_share_posted_at' => CarbonImmutable::now(),
            'exchange_share_wallet_transaction_id' => $transactionId,
        ])->save();

        $this->followWithPlatformFee($case, $case->exchange_share_breakdown ?? [], PlatformFeeEntry::EXCHANGED, $transactionId);

        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_share_posted',
            actorType: 'system',
            auditableType: OrderReturn::class,
            auditableId: $case->id,
            after: [
                'reference' => $case->reference,
                'share' => $share->toDecimal(),
                'status' => $status,
                'wallet_transaction_id' => $transactionId,
                'breakdown' => $case->exchange_share_breakdown,
            ],
            accountId: $case->business_account_id,
            module: 'return',
        ));
    }

    /**
     * The Platform fee's rate for this exchange (D140): the first order's, and once its
     * share is posted the one it was posted at. None on an order paid before the
     * Platform fee, whose exchange pays the COD fee on its cash.
     */
    protected function platformFeePercent(OrderReturn $case): ?string
    {
        return in_array($case->exchange_share_status, self::POSTED, true)
            ? $case->exchange_share_breakdown['platform_fee_percent'] ?? null
            : $this->platformFeeTerms->of($case->originalOrder)?->percent;
    }

    /**
     * Keep the exchange's part of the Platform fee where the share just moved to
     * (D140). Nothing for one under the COD fee. An exchange settled before the sale
     * it is of gives that order its rate for good: this one.
     *
     * @param  array<string, mixed>  $breakdown  the figures the share now stands on; none when nothing of it does
     */
    protected function followWithPlatformFee(OrderReturn $case, array $breakdown, string $cause, ?int $transactionId = null): void
    {
        $order = $case->originalOrder;
        $fee = $this->platformFeePercent($case) === null ? null : $this->platformFeeTerms->of($order);
        $figure = fn (string $key): Money => Money::fromDecimal((string) ($breakdown[$key] ?? '0'), Currency::from($case->currency_code));
        $settled = in_array($case->exchange_share_status, self::POSTED, true) || ! $figure('platform_fee')->isZero();

        // Nothing was taken at any rate yet, and nothing is now.
        if ($order === null || $fee === null || (! $fee->exists && ! $settled)) {
            return;
        }

        $fee = $this->platformFeeRecords->handle($order) ?? $fee;

        $this->platformFees->handle(
            fee: $fee,
            paymentMethod: $fee->payment_method,
            products: $figure('platform_fee_products'),
            stands: $figure('platform_fee'),
            cause: $cause,
            subject: $case,
            walletTransactionId: $transactionId,
            track: 'exchange:'.$case->public_id,
        );
    }

    /**
     * A technical failure: recorded on the case, in its own transaction after
     * the failed one rolled back, and tried again an hour later.
     */
    protected function fail(int $caseId, Throwable $throwable): void
    {
        $this->log->channel('wallet')->error('An exchange share could not be posted', [
            'case' => $caseId,
            'error' => $throwable->getMessage(),
        ]);

        $this->database->transaction(function () use ($caseId): void {
            /** @var OrderReturn|null $case */
            $case = OrderReturn::query()->lockForUpdate()->find($caseId);

            if ($case === null || ! in_array($case->exchange_share_status, [self::HOLDING, self::FAILED], true)) {
                return;
            }

            // The hour before it is tried again counts from now.
            $case->forceFill(['exchange_share_status' => self::FAILED, 'exchange_share_reason' => 'technical_failure'])->touch();
        });
    }

    protected function quietly(int $caseId, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $throwable) {
            $this->log->channel('wallet')->error('An exchange share sweep step failed', [
                'case' => $caseId,
                'error' => $throwable->getMessage(),
            ]);
        }
    }
}
