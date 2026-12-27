<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Damage\Enums\DamageStatus;
use App\Domain\Damage\Models\OrderDamage;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\CollectionChannel;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderProceedsSettlement;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Models\PartnerStorefrontProfitTopUp;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Actions\RecordOrderPlatformFee;
use App\Domain\PlatformFee\Actions\SettlePlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Notifications\Orders\StorefrontProfitUpdated;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Log\LogManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

/**
 * Works out, holds and credits a Partner's profit on one Storefront order.
 *
 * {@see sync()} is called whenever something the profit depends on happens —
 * Delivered, a collection confirmed, a payment settled, a return, a cancellation
 * — and is safe to call any number of times: it reads the facts from their own
 * records, works the figures out again from frozen values only, and decides
 * where the profit stands. It never credits anything.
 *
 * {@see release()} is the minute sweep's half: a profit whose 24-hour hold has
 * ended is checked once more under its lock and, if nothing blocks it, credited
 * to the Partner's withdrawable balance under `partner-storefront-profit:{order}`
 * — at most once, whatever happens around it.
 *
 * After it is credited, a return takes back what the returned units earned by a
 * compensating debit from withdrawable money, never into a negative balance;
 * what the Wallet cannot carry is recorded as owed and taken by the sweep when it
 * can.
 *
 * The order's Platform fee (D140) is recorded as taken at the moment the sale is
 * settled, which is also when an order paid on delivery gets its rate for good, and
 * as given back when products of it are ({@see followWithPlatformFee()}).
 */
class SettleStorefrontProfit
{
    public function __construct(
        protected DatabaseManager $database,
        protected StorefrontProfitCalculator $calculator,
        protected WalletService $wallet,
        protected OpenWallet $wallets,
        protected RecordAuditLog $audit,
        protected LogManager $log,
        protected PostDeliveryCharge $deliveryCharges,
        protected PartnerPayables $payables,
        protected SettlePlatformFee $platformFees,
        protected RecordOrderPlatformFee $platformFeeRecords,
        protected PlatformFeeTerms $platformFeeTerms,
    ) {}

    /**
     * Bring one order's profit up to date with its facts. Null for an order that
     * is not a Storefront order.
     */
    public function sync(Order $order): ?PartnerStorefrontProfit
    {
        if ($order->source !== OrderSource::Website) {
            return null;
        }

        return $this->locked($order, fn (PartnerStorefrontProfit $profit, Order $lockedOrder) => $this->refresh($profit, $lockedOrder));
    }

    /**
     * {@see sync()}, once the surrounding transaction has committed — what the
     * delivery, payment and return paths call. A failure here is logged and
     * never undoes the change that triggered it; the minute sweep catches up.
     */
    public function syncAfterCommit(Order $order): void
    {
        if ($order->source !== OrderSource::Website) {
            return;
        }

        $orderId = $order->id;

        DB::afterCommit(function () use ($orderId): void {
            try {
                $fresh = Order::query()->find($orderId);

                if ($fresh !== null) {
                    $this->sync($fresh);
                }
            } catch (Throwable $throwable) {
                $this->log->channel('wallet')->error('A Storefront profit could not be brought up to date', [
                    'order' => $orderId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        });
    }

    /**
     * The order's cancellation was taken back ({@see ReinstateCancelledOrder}): its
     * profit is open again, and follows the order's facts as if it had never been
     * cancelled. Nothing was credited while it was. Works nothing out itself, so it can
     * be part of the change that takes the cancellation back: an order never goes ahead
     * with a profit that is cancelled for good (found 2026-12-27).
     *
     * @return bool whether it was cancelled with its order, and is open now
     */
    public function reopen(Order $order): bool
    {
        return $this->locked($order, function (PartnerStorefrontProfit $profit, Order $lockedOrder): bool {
            if ($profit->status !== StorefrontProfitStatus::Cancelled || $profit->status_reason !== 'order_cancelled' || $lockedOrder->cancelled_at !== null) {
                return false;
            }

            $profit->transitionTo(StorefrontProfitStatus::AwaitingFacts);
            $profit->forceFill(['status_reason' => 'awaiting_delivery'])->save();
            $this->announce($profit, StorefrontProfitStatus::Cancelled);

            return true;
        });
    }

    /**
     * Staff confirm the cash collected on delivery for a Storefront order.
     *
     * The whole order's collection, once: a second confirmation of the same
     * amount changes nothing; a different amount is refused. An amount other
     * than the order's total is recorded as collected, and the profit waits for
     * a person rather than being credited.
     */
    public function confirmCodCollection(User $actor, Order $order, Money $amount): PartnerStorefrontProfit
    {
        if ($order->source !== OrderSource::Website) {
            throw new InvalidArgumentException(__('storefront_profit.refused.not_storefront'));
        }

        if ($order->payment?->gateway_ownership !== null) {
            throw new InvalidArgumentException(__('storefront_profit.refused.not_cod'));
        }

        if ($amount->isNegative() || $amount->currency->value !== $order->currency_code) {
            throw new InvalidArgumentException(__('storefront_profit.refused.amount_invalid'));
        }

        return $this->locked($order, function (PartnerStorefrontProfit $profit, Order $lockedOrder) use ($actor, $amount) {
            // A collection taken from the delivery itself is the order's total,
            // assumed; until the profit is credited, staff may still record that
            // the courier collected a different amount.
            $assumedFromDelivery = $profit->collected_at !== null
                && $profit->cod_confirmed_by === null
                && ! in_array($profit->status, [StorefrontProfitStatus::Released, StorefrontProfitStatus::Cancelled], true);

            if ($profit->collected_at !== null) {
                if ($profit->collected_amount?->equals($amount) === true) {
                    return $profit;
                }

                if (! $assumedFromDelivery) {
                    throw new InvalidArgumentException(__('storefront_profit.refused.already_collected'));
                }
            }

            $profit->forceFill([
                'collection_channel' => CollectionChannel::Cod,
                'collected_at' => $profit->collected_at ?? CarbonImmutable::now(),
                'collected_amount' => $amount,
                'cod_confirmed_by' => $actor->id,
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'storefront_profit.cod_collected',
                actorId: $actor->id,
                auditableType: PartnerStorefrontProfit::class,
                auditableId: $profit->id,
                after: ['order' => $lockedOrder->reference, 'amount' => $amount->toDecimal(), 'order_total' => $lockedOrder->total->toDecimal()],
                accountId: $profit->business_account_id,
                module: PermissionModule::Order->value,
                isSensitive: ! $amount->equals($lockedOrder->total),
            ));

            return $this->refresh($profit, $lockedOrder);
        });
    }

    /**
     * The sweep's step for one profit: credit it if its hold has ended and
     * nothing blocks it. A technical failure marks it failed for staff to retry.
     */
    public function release(int $profitId, ?CarbonImmutable $now = null): PartnerStorefrontProfit
    {
        $now ??= CarbonImmutable::now();
        $orderId = (int) PartnerStorefrontProfit::query()->whereKey($profitId)->value('order_id');

        /** @var Order $order */
        $order = Order::query()->findOrFail($orderId);

        try {
            return $this->locked($order, function (PartnerStorefrontProfit $profit, Order $lockedOrder) use ($now) {
                $this->refresh($profit, $lockedOrder, $now);

                if ($profit->status === StorefrontProfitStatus::Holding && $profit->release_at !== null && $profit->release_at->lessThanOrEqualTo($now)) {
                    $this->credit($profit, $lockedOrder);
                }

                return $profit;
            });
        } catch (Throwable $throwable) {
            return $this->fail($profitId, $throwable);
        }
    }

    /**
     * Work a profit that has not been credited out again from the order's
     * frozen figures, under the order's lock, before it can release. Credits
     * nothing and posts nothing: an unproven cost leaves it waiting for review.
     * Null when the order has no profit or it is no longer unsettled.
     */
    public function recalculate(Order $order): ?PartnerStorefrontProfit
    {
        if (PartnerStorefrontProfit::query()->where('order_id', $order->id)->doesntExist()) {
            return null;
        }

        return $this->locked($order, function (PartnerStorefrontProfit $profit, Order $lockedOrder): ?PartnerStorefrontProfit {
            if (! $profit->status->isUnsettled()) {
                return null;
            }

            return $this->refresh($profit, $lockedOrder);
        });
    }

    /**
     * Staff ask for a failed credit to be tried again. Only a technical failure
     * can be retried; anything else is decided by the profit's own facts.
     */
    public function retry(User $actor, PartnerStorefrontProfit $profit): PartnerStorefrontProfit
    {
        if ($profit->status !== StorefrontProfitStatus::Failed) {
            throw new InvalidArgumentException(__('storefront_profit.refused.not_failed'));
        }

        $this->database->transaction(function () use ($actor, $profit): void {
            /** @var PartnerStorefrontProfit $locked */
            $locked = PartnerStorefrontProfit::query()->lockForUpdate()->findOrFail($profit->id);

            if ($locked->status !== StorefrontProfitStatus::Failed) {
                return;
            }

            $locked->transitionTo(StorefrontProfitStatus::Holding);
            $locked->forceFill(['status_reason' => null])->save();

            $this->audit->handle(new AuditEntry(
                action: 'storefront_profit.retry_requested',
                actorId: $actor->id,
                auditableType: PartnerStorefrontProfit::class,
                auditableId: $locked->id,
                before: ['status' => StorefrontProfitStatus::Failed->value, 'failure' => $locked->failure_message],
                accountId: $locked->business_account_id,
                module: PermissionModule::Order->value,
            ));
        });

        return $this->release($profit->id);
    }

    /**
     * Hold a profit for a person: nothing is credited until it is cleared.
     * Only before anything was credited; a repeat changes nothing.
     */
    public function placeReviewHold(PartnerStorefrontProfit $profit, string $reason): PartnerStorefrontProfit
    {
        return $this->locked($profit->order, function (PartnerStorefrontProfit $locked, Order $order) use ($reason) {
            if ($locked->review_hold === null && $locked->status->isUnsettled()) {
                $locked->forceFill(['review_hold' => $reason, 'review_hold_at' => CarbonImmutable::now()])->save();

                $this->audit->handle(new AuditEntry(
                    action: 'storefront_profit.review_hold_placed',
                    actorType: 'system',
                    auditableType: PartnerStorefrontProfit::class,
                    auditableId: $locked->id,
                    after: ['order' => $order->reference, 'reason' => $reason],
                    accountId: $locked->business_account_id,
                    module: PermissionModule::Order->value,
                    isSensitive: true,
                ));
            }

            return $this->refresh($locked, $order);
        });
    }

    /**
     * Staff have looked and the profit stands: the hold comes off and the
     * profit follows its facts again — credited by the sweep when due, once,
     * under the order's own key.
     */
    public function clearReviewHold(User $actor, PartnerStorefrontProfit $profit, string $reason): PartnerStorefrontProfit
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new InvalidArgumentException(__('validation.min.string', ['attribute' => 'reason', 'min' => 10]));
        }

        return $this->locked($profit->order, function (PartnerStorefrontProfit $locked, Order $order) use ($actor, $reason) {
            if ($locked->review_hold === null) {
                return $locked;
            }

            $before = $locked->review_hold;
            $locked->forceFill(['review_hold' => null, 'review_hold_at' => null])->save();

            $this->audit->handle(new AuditEntry(
                action: 'storefront_profit.review_hold_cleared',
                actorId: $actor->id,
                auditableType: PartnerStorefrontProfit::class,
                auditableId: $locked->id,
                before: ['review_hold' => $before],
                reason: $reason,
                accountId: $locked->business_account_id,
                module: PermissionModule::Order->value,
                isSensitive: true,
            ));

            return $this->refresh($locked, $order);
        });
    }

    /**
     * Pay the difference on a profit already credited that is now worth more —
     * as when the formula was restated on 2026-11-28. Only for a released
     * profit with nothing open against it and no review hold; the amount is
     * worked out again under the order's lock, so a second call finds nothing
     * left to pay. Returns what was paid, or null.
     */
    public function topUp(Order $order, string $reason): ?Money
    {
        if ($order->source !== OrderSource::Website) {
            return null;
        }

        return $this->locked($order, function (PartnerStorefrontProfit $profit, Order $lockedOrder) use ($reason): ?Money {
            $this->refresh($profit, $lockedOrder);

            if ($profit->status !== StorefrontProfitStatus::Released
                || $profit->profit_amount === null
                || $profit->review_hold !== null
                || $this->blocker($lockedOrder) !== null
                || $profit->reversals()->where('status', PartnerStorefrontProfitReversal::STATUS_OWED)->exists()) {
                return null;
            }

            $entitled = $profit->profit_amount->minus($profit->legacy_credited_amount);
            $claimed = $profit->claimedTotal();
            $due = $entitled->minus($profit->creditedTotal()->minus($claimed));

            if (! $due->isPositive()) {
                return null;
            }

            $this->payTopUp($profit, $lockedOrder, $due, $reason);

            return $due;
        });
    }

    /**
     * Pay more on a profit already credited, as a credit of its own.
     */
    protected function payTopUp(PartnerStorefrontProfit $profit, Order $order, Money $due, string $reason): PartnerStorefrontProfitTopUp
    {
        $key = 'partner-storefront-profit-top-up:'.$order->public_id.':'.($profit->topUps()->count() + 1);

        $transaction = $this->wallet->credit(
            $this->wallets->handle($profit->businessAccount, Currency::from($profit->currency_code)),
            LedgerTransactionType::SalesCredit,
            $due,
            new PostingContext(
                source: 'partner_storefront_profit',
                description: __('storefront_profit.ledger.top_up', ['order' => $order->reference]),
                idempotencyKey: $key,
                reason: $reason,
            ),
            BalanceType::Withdrawable,
        );

        /** @var PartnerStorefrontProfitTopUp $topUp */
        $topUp = PartnerStorefrontProfitTopUp::create([
            'partner_storefront_profit_id' => $profit->id,
            'currency_code' => $profit->currency_code,
            'amount' => $due,
            'idempotency_key' => $key,
            'wallet_transaction_id' => $transaction->id,
            'reason' => $reason,
            'created_at' => CarbonImmutable::now(),
        ]);

        $profit->forceFill(['topped_up_amount' => $profit->topped_up_amount->plus($due)])->save();

        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.topped_up',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            before: ['credited' => $profit->creditedTotal()->minus($due)->toDecimal()],
            after: ['order' => $order->reference, 'amount' => $due->toDecimal(), 'profit' => $profit->profit_amount?->toDecimal(), 'credited' => $profit->creditedTotal()->toDecimal()],
            reason: $reason,
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
        ));

        $this->notifyPartner($profit, StorefrontProfitUpdated::RELEASED, $due);

        return $topUp;
    }

    /**
     * Take an owed reversal when the Wallet can carry it.
     */
    public function recover(PartnerStorefrontProfitReversal $reversal): PartnerStorefrontProfitReversal
    {
        $this->database->transaction(function () use ($reversal): void {
            /** @var PartnerStorefrontProfit $profit */
            $profit = PartnerStorefrontProfit::query()->lockForUpdate()->findOrFail($reversal->partner_storefront_profit_id);

            /** @var PartnerStorefrontProfitReversal $locked */
            $locked = PartnerStorefrontProfitReversal::query()->lockForUpdate()->findOrFail($reversal->id);

            if ($locked->status === PartnerStorefrontProfitReversal::STATUS_OWED) {
                $this->postReversal($profit, $locked);
            }

            $reversal->setRawAttributes($locked->getAttributes(), sync: true);
        });

        return $reversal;
    }

    /**
     * Lock the order and its profit (created on first use) and run `$work`.
     *
     * @template T
     *
     * @param  callable(PartnerStorefrontProfit, Order): T  $work
     * @return T
     */
    protected function locked(Order $order, callable $work): mixed
    {
        $attempt = function () use ($order, $work) {
            return $this->database->transaction(function () use ($order, $work) {
                /** @var Order $lockedOrder */
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

                $profit = PartnerStorefrontProfit::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first()
                    ?? PartnerStorefrontProfit::create([
                        'order_id' => $lockedOrder->id,
                        'business_account_id' => $lockedOrder->business_account_id,
                        'currency_code' => $lockedOrder->currency_code,
                        'status' => StorefrontProfitStatus::AwaitingFacts,
                        'released_amount' => Money::zero(Currency::from($lockedOrder->currency_code)),
                        'topped_up_amount' => Money::zero(Currency::from($lockedOrder->currency_code)),
                        'reversed_amount' => Money::zero(Currency::from($lockedOrder->currency_code)),
                        'legacy_credited_amount' => Money::zero(Currency::from($lockedOrder->currency_code)),
                    ]);

                return $work($profit, $lockedOrder);
            });
        };

        try {
            return $attempt();
        } catch (UniqueConstraintViolationException $exception) {
            // Two first events for the same order raced; the unique index kept one row.
            if (PartnerStorefrontProfit::query()->where('order_id', $order->id)->doesntExist()) {
                throw $exception;
            }

            return $attempt();
        }
    }

    /**
     * Read the facts, work the figures out again and decide where the profit
     * stands. Credits nothing; posts a compensating debit only for a profit that
     * was already credited and has since shrunk.
     */
    protected function refresh(PartnerStorefrontProfit $profit, Order $order, ?CarbonImmutable $now = null): PartnerStorefrontProfit
    {
        $before = $profit->status;
        $currency = Currency::from($order->currency_code);

        $this->readFacts($profit, $order);

        $lines = $this->calculator->lines($order);
        // Not yet credited: the current formula, at the Platform fee in force while
        // the order awaits payment (D140). Credited: the one it was credited under,
        // at the rate it was credited at, so a later recalculation never takes back
        // what it was not under and a later rate never rewrites it
        // ({@see PlatformFeeTerms}, {@see StorefrontProfitCalculator::codChargePercentFor()}).
        $fixed = $profit->figuresAreFixed();
        $formula = $fixed ? (int) $profit->formula_version : $this->calculator->currentFormula($order);
        $totals = $this->calculator->totals($order, $lines, $formula);
        // While nobody has counted a partial delivery its collection is unknown, and the
        // 24 hours still run from the delivery (D74): a price raised later never counts.
        $holdEnds = $this->holdEndsAt($profit)
            ?? (OrderDeliveryOutcome::awaitsCount($order) ? $profit->delivered_at?->addHours(PartnerStorefrontProfit::HOLD_HOURS) : null);
        $holdEnded = $holdEnds?->lessThanOrEqualTo($now ?? CarbonImmutable::now()) === true;
        $coveredWhenItCounted = false;
        $shortWhenItCounted = true;

        // A loss is judged on the price its hold ended on (D72): what the price did
        // afterwards never makes a Partner owe, nor owe more.
        if ($holdEnded && ! $fixed && $totals['profit']?->isNegative() === true) {
            $prices = $this->pricesAtHoldEnd($profit, $lines);
            $then = $prices === null ? null : $this->calculator->lines($order, unitPrices: $prices);
            $thenTotals = $then === null ? null : $this->calculator->totals($order, $then, $formula);

            $coveredWhenItCounted = $thenTotals !== null && $thenTotals['profit']?->isNegative() !== true;
            // Any loss it was then, of fees alone included, is owed (owner, 2026-12-18).
            $shortWhenItCounted = $then !== null && ! $coveredWhenItCounted;

            if ($thenTotals !== null && $thenTotals['profit']?->isNegative() === true && $thenTotals['profit']->greaterThan($totals['profit'])) {
                [$lines, $totals] = [$then, $thenTotals];
            }
        }

        $this->writeLines($profit, $lines, holdRunning: ! $holdEnded);

        $profit->forceFill([
            'selling_amount' => $totals['selling'],
            'cost_amount' => $totals['cost'],
            'profit_amount' => $totals['profit'],
            'formula_version' => $formula,
            'legacy_credited_amount' => $this->legacyCredited($order, $currency),
            'breakdown' => $this->breakdown($order, $lines, $totals),
        ]);

        // The COD fee rate it was worked out at, kept once it is credited or
        // charged. An order under the Platform fee has none.
        if (! $fixed) {
            $profit->forceFill(['cod_charge_percent' => $formula >= StorefrontProfitCalculator::PLATFORM_FEE_FORMULA ? null : $totals['cod_charge_percent']]);
        }

        if ($profit->status === StorefrontProfitStatus::Released) {
            $reversal = $this->takeBackWhatNoLongerStands($profit, $order);
            $profit->save();
            $this->chargeLossCountedLate($profit, $order);
            $this->followWithPlatformFee($profit, $order, reversal: $reversal);

            return $profit;
        }

        // Settled for good: cancelled, or credited and all of it taken back since.
        if (! $profit->status->isUnsettled()) {
            $profit->save();

            if ($profit->status === StorefrontProfitStatus::Reversed) {
                $this->followWithPlatformFee($profit, $order);
            }

            return $profit;
        }

        [$status, $reason] = $this->decide($profit, $order, $coveredWhenItCounted, $shortWhenItCounted);

        // A technical failure stays failed until staff retry it — unless the
        // order's own facts have since ruled the credit out.
        if ($before === StorefrontProfitStatus::Failed && in_array($status, [StorefrontProfitStatus::Holding, StorefrontProfitStatus::AwaitingFacts], true)) {
            $status = StorefrontProfitStatus::Failed;
            $reason = 'technical_failure';
        }

        // Exactly 24 hours after the later of the authoritative Delivered time
        // and the authoritative collection time; a later block or review does
        // not move it.
        $profit->forceFill([
            'status_reason' => $reason,
            'release_at' => $this->holdEndsAt($profit),
        ]);

        if ($status !== $before) {
            $profit->transitionTo($status);
        }

        $profit->save();

        $undone = $this->undone($order, $lines);
        $this->followWithPayable($profit, $order, $undone);
        $this->followWithPlatformFee($profit, $order, $undone);

        if ($status !== $before) {
            $this->announce($profit, $before);
        }

        return $profit;
    }

    /**
     * The whole calculation, frozen with the profit so it can be shown and
     * checked: the final selling price (delivery included once), the delivery
     * charge, the tax and the Partner base cost (the wholesale price) taken out
     * of it once each, what Banij keeps and the Partner's profit.
     *
     * @param  list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>  $lines
     * @param  array{selling: Money, goods: Money, delivery: Money, tax: Money, fees: Money, collection: Money, platform_fee: Money, platform_fee_percent: string|null, platform_fee_products: Money, cod_charge: Money, cod_charge_percent: string, cod_adjustment: Money, gateway_fee: Money, gateway_fee_percent: string|null, gateway_fee_payer: string|null, customer_gateway_fee: Money, cost: Money|null, prepaid_cost: Money, profit: Money|null, banij_receivable: Money|null, formula: int, payment_method: string}  $totals
     * @return array<string, mixed>
     */
    protected function breakdown(Order $order, array $lines, array $totals): array
    {
        $deliveryTax = $order->delivery_tax ?? Money::zero($order->delivery->currency);

        return [
            'formula' => match (true) {
                $totals['formula'] >= StorefrontProfitCalculator::PLATFORM_FEE_FORMULA => 'final_selling_price - calculated_wholesale_price - delivery_charge - tax - banij_fees - platform_fee',
                $totals['formula'] >= 2 => 'final_selling_price - calculated_wholesale_price - delivery_charge - tax - banij_fees - cod_charge',
                default => 'final_selling_price - calculated_wholesale_price - delivery_charge - tax - banij_fees',
            },
            'formula_version' => $totals['formula'],
            'payment_method' => $totals['payment_method'],
            'customer_collection' => $totals['collection']->toDecimal(),
            // The Platform fee, the order's rate and the products it is on (D140): no
            // rate on an order paid before it, which has the COD fee.
            'platform_fee' => $totals['platform_fee']->toDecimal(),
            'platform_fee_percent' => $totals['platform_fee_percent'],
            'platform_fee_products' => $totals['platform_fee_products']->toDecimal(),
            'cod_charge' => $totals['cod_charge']->toDecimal(),
            // A reduced collection staff recorded with a reason (D55): the Partner's alone.
            'cod_adjustment' => $totals['cod_adjustment']->toDecimal(),
            // The COD fee rate it is worked out at: kept once credited.
            'cod_charge_percent' => $totals['formula'] >= 2 && $totals['formula'] < StorefrontProfitCalculator::PLATFORM_FEE_FORMULA && $totals['payment_method'] === 'cod' ? $totals['cod_charge_percent'] : '0',
            // The payment gateway fee, on an order paid online (D54).
            'gateway_fee' => $totals['gateway_fee']->toDecimal(),
            'gateway_fee_percent' => $totals['gateway_fee_percent'],
            'gateway_fee_payer' => $totals['gateway_fee_payer'],
            'customer_gateway_fee' => $totals['customer_gateway_fee']->toDecimal(),
            'customer_total' => $order->total->toDecimal(),
            'discount' => $order->discount->toDecimal(),
            'product_tax_added' => $order->tax->toDecimal(),
            'product_tax_included' => $order->tax_included->toDecimal(),
            'final_selling_price' => $totals['selling']->toDecimal(),
            'delivery_charge' => $totals['delivery']->toDecimal(),
            'delivery_tax' => $deliveryTax->toDecimal(),
            'tax_not_owned' => $totals['tax']->toDecimal(),
            'banij_fees' => $totals['fees']->toDecimal(),
            'net_product_selling' => $totals['goods']->toDecimal(),
            'calculated_wholesale_price_total' => $totals['cost']?->toDecimal(),
            // The Partner's own units: already paid when bought, reported, never charged (formula 4).
            'prepaid_cost' => $totals['prepaid_cost']->toDecimal(),
            'banij_receivable' => $totals['banij_receivable']?->toDecimal(),
            'partner_profit' => $totals['profit']?->toDecimal(),
            'lines' => array_map(fn (array $line) => [
                'line' => $line['item']->public_id,
                'basis' => $line['basis'],
                'quantity' => $line['quantity'],
                'returned' => $line['returned'],
                'net_selling' => $line['selling']->toDecimal(),
                'calculated_wholesale_price' => $line['cost']?->toDecimal(),
                'unproven' => $line['unproven'],
            ], $lines),
        ];
    }

    /**
     * The two facts, each from its own authoritative record.
     */
    protected function readFacts(PartnerStorefrontProfit $profit, Order $order): void
    {
        // Delivered: when the delivery history first recorded it — or, for a
        // partial delivery, when the customer took what they kept (D65).
        $deliveredAt = OrderDeliveryStatusChange::query()
            ->where('order_id', $order->id)
            ->whereIn('new_status', [OrderDeliveryStatus::Delivered->value, OrderDeliveryStatus::PartiallyDelivered->value])
            ->orderBy('changed_at')
            ->orderBy('id')
            ->value('changed_at');

        $profit->forceFill(['delivered_at' => $deliveredAt === null ? null : CarbonImmutable::parse($deliveredAt)]);

        // Paid online: the payment's own frozen ownership decides the channel.
        $payment = $order->payment;
        $channel = CollectionChannel::forOwnership($payment?->gateway_ownership);

        if ($payment !== null && $channel !== null) {
            $profit->forceFill(['collection_channel' => $channel]);

            if ($payment->status->isSettled() && $profit->collected_at === null) {
                $profit->forceFill([
                    'collected_at' => $payment->completed_at ?? CarbonImmutable::now(),
                    'collected_amount' => $payment->amount,
                ]);
            }

            return;
        }

        // What staff confirmed the courier collected on a delivered COD order
        // (D55): the latest confirmation stands until the profit is credited.
        // The 24 hours still count from delivery.
        $outcome = OrderDeliveryOutcome::currentFor($order);
        $countedLate = $profit->status === StorefrontProfitStatus::Released && $outcome?->countedAfter($profit->released_at) === true;

        // Partly delivered, and the customer kept none of it (D74): all that was
        // collected is what they paid for the delivery.
        if ($outcome?->nothingKept() === true && $profit->delivered_at !== null && ($countedLate || $profit->status->isUnsettled())) {
            $profit->forceFill([
                'collection_channel' => CollectionChannel::Cod,
                'collected_at' => $profit->collected_at ?? $profit->delivered_at,
                'collected_amount' => $outcome->delivery_charge_collected ?? Money::zero(Currency::from($order->currency_code)),
                'cod_confirmed_by' => $outcome->actor_id ?? $profit->cod_confirmed_by,
            ]);

            return;
        }

        if ($outcome !== null
            && in_array($outcome->outcome, [DeliveryOutcome::Delivered, DeliveryOutcome::PartiallyDelivered], true)
            && $outcome->collected_cod_amount !== null
            && $profit->delivered_at !== null
            && ($countedLate || $profit->status->isUnsettled())) {
            $profit->forceFill([
                'collection_channel' => CollectionChannel::Cod,
                'collected_at' => $profit->collected_at ?? $profit->delivered_at,
                'collected_amount' => $outcome->collected_cod_amount,
                'cod_confirmed_by' => $outcome->actor_id ?? $profit->cod_confirmed_by,
            ]);

            return;
        }

        // Cash on delivery already confirmed by staff on the earlier, per-line
        // settlement: authoritative only when every line of the order carries
        // it — then the order's collection is when the last line was confirmed,
        // and how much is what they add up to.
        if ($profit->collected_at === null) {
            $lines = OrderProceedsSettlement::query()->where('order_id', $order->id)->get();
            $itemIds = $order->items()->pluck('id');

            if ($itemIds->isNotEmpty()
                && $lines->count() === $itemIds->count()
                && $lines->every(fn (OrderProceedsSettlement $line) => $line->cod_collected_at !== null && $line->cod_amount_collected !== null)) {
                $currency = Currency::from($order->currency_code);

                $profit->forceFill([
                    'collection_channel' => CollectionChannel::Cod,
                    'collected_at' => $lines->max('cod_collected_at'),
                    'collected_amount' => $lines->reduce(fn (Money $sum, OrderProceedsSettlement $line) => $sum->plus($line->cod_amount_collected ?? Money::zero($currency)), Money::zero($currency)),
                ]);
            }
        }

        // Otherwise delivery is the collection: the courier hands the parcel
        // over only against the order's cash, so a delivered COD order is paid
        // in full at the moment it was delivered (D40, amended 2026-11-28). Never a
        // parcel the customer took only part of: how much was paid is for the count
        // to say (D74).
        if ($profit->collected_at === null && $profit->delivered_at !== null && $order->isCashOnDelivery() && ! OrderDeliveryOutcome::awaitsCount($order)) {
            $profit->forceFill([
                'collection_channel' => CollectionChannel::Cod,
                'collected_at' => $profit->delivered_at,
                'collected_amount' => $order->total,
            ]);
        }
    }

    /**
     * @param  list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>  $lines
     */
    protected function writeLines(PartnerStorefrontProfit $profit, array $lines, bool $holdRunning): void
    {
        foreach ($lines as $line) {
            PartnerStorefrontProfitLine::query()->updateOrCreate(
                ['order_item_id' => $line['item']->id],
                [
                    'partner_storefront_profit_id' => $profit->id,
                    'currency_code' => $line['selling']->currency->value,
                    'cost_basis' => $line['basis'],
                    'quantity' => $line['quantity'],
                    'returned_quantity' => $line['returned'],
                    'selling_amount' => $line['selling'],
                    'cost_amount' => $line['cost'],
                    'wholesale_unit_price' => $line['unit_cost'],
                    ...($holdRunning ? ['hold_end_unit_price' => $line['unit_cost']] : []),
                    'profit_amount' => $line['profit'],
                    'unproven_reason' => $line['unproven'],
                ],
            );
        }
    }

    /**
     * @return array{0: StorefrontProfitStatus, 1: string|null}
     */
    protected function decide(PartnerStorefrontProfit $profit, Order $order, bool $coveredWhenItCounted, bool $shortWhenItCounted): array
    {
        if ($order->cancelled_at !== null) {
            return [StorefrontProfitStatus::Cancelled, 'order_cancelled'];
        }

        // Never delivered, and the customer has had their money back (D56).
        if ($order->delivery_status === OrderDeliveryStatus::Refunded && $profit->delivered_at === null) {
            return [StorefrontProfitStatus::Cancelled, 'refunded_undelivered'];
        }

        if ($profit->collection_channel === CollectionChannel::PartnerGatewayExternal) {
            return [StorefrontProfitStatus::ReportedOnly, 'partner_gateway'];
        }

        if ($profit->delivered_at === null) {
            return [StorefrontProfitStatus::AwaitingFacts, 'awaiting_delivery'];
        }

        // Partly delivered, and nobody has recorded what the customer kept (D74):
        // the figures are still the whole order's, so nothing is paid on them.
        if (OrderDeliveryOutcome::awaitsCount($order)) {
            return [StorefrontProfitStatus::ReviewRequired, 'kept_not_recorded'];
        }

        if (OrderDeliveryOutcome::currentFor($order)?->nothingKept() === true) {
            return [StorefrontProfitStatus::NoProfit, 'nothing_kept'];
        }

        if ($profit->collected_at === null) {
            return [StorefrontProfitStatus::AwaitingFacts, 'awaiting_collection'];
        }

        if (($blocker = $this->blocker($order)) !== null) {
            return [StorefrontProfitStatus::Blocked, $blocker];
        }

        // Something a person must look at that the figures cannot clear: an
        // earlier credit that may already be this profit, or a Delivered time
        // the records cannot prove.
        if ($profit->review_hold !== null) {
            return [StorefrontProfitStatus::ReviewRequired, $profit->review_hold];
        }

        // A reduced collection staff recorded with a reason (D55) is explained:
        // what was collected plus what the customer was let off is the total.
        // On a partial delivery the total is what the kept units come to (D65).
        $outcome = OrderDeliveryOutcome::currentFor($order);
        $expected = $outcome?->outcome === DeliveryOutcome::PartiallyDelivered && $outcome->kept_quantities !== null && $outcome->payment_method === 'cod'
            ? ($profit->selling_amount ?? $order->total)
            : $order->total;
        // Paid online, then made smaller by an edit (D38): the difference was the
        // customer's, refunded or not once that is decided, and never part of this sale.
        $collected = $order->isCashOnDelivery() ? $profit->collected_amount : $profit->collected_amount?->minus($this->settledChanges($order));
        $adjusted = $outcome !== null && $outcome->hasApprovedCodAdjustment()
            && $profit->collected_amount?->plus($outcome->cod_adjustment_amount)->equals($expected) === true;

        if (! $adjusted && $collected?->equals($expected) !== true) {
            return [StorefrontProfitStatus::ReviewRequired, 'collection_mismatch'];
        }

        if ($profit->profit_amount === null) {
            return [StorefrontProfitStatus::ReviewRequired, 'cost_unproven'];
        }

        if ($profit->profit_amount->isNegative()) {
            // Charged below its wholesale price already (D72): that stands, and no
            // other charge is raised for the same loss.
            // One staff set to nothing or cancelled (D126) was charged all the same.
            $payable = PartnerPayable::query()->where('order_id', $order->id)->first();
            $charged = $payable !== null && ! $payable->wasUndoneBySale();

            if (! $adjusted || $charged) {
                return $this->decideWholesaleShortfall($profit, $order, $shortWhenItCounted);
            }

            // The reduced collection did not make the loss: a price raised after the
            // hold ended did. Nobody is charged for that.
            if ($coveredWhenItCounted && ! $this->codShortfallCharged($order)) {
                return [StorefrontProfitStatus::ReviewRequired, 'negative_profit'];
            }

            // The adjustment took the profit below zero: the Partner owes the
            // shortfall, charged when the hold ends, like a profit is paid.
            return $this->codShortfallCharged($order)
                ? [StorefrontProfitStatus::NoProfit, 'cod_shortfall']
                : [StorefrontProfitStatus::Holding, 'cod_shortfall'];
        }

        $due = $profit->profit_amount->minus($profit->legacy_credited_amount);

        if (! $due->isPositive()) {
            return [StorefrontProfitStatus::NoProfit, $profit->legacy_credited_amount->isPositive() ? 'already_credited' : 'zero_profit'];
        }

        return [StorefrontProfitStatus::Holding, null];
    }

    /**
     * Below zero: the Partner owes what is missing (D72, made general by the
     * owner on 2026-12-18), charged when the hold ends, at the moment a profit
     * would have been paid — from the wallet, and whatever it cannot carry stays
     * owed. Every loss, whatever caused it (a product below its wholesale price,
     * or the fees alone), whenever it was delivered, and on a price or cost staff
     * typed in as well: no person decides it. Only a loss the sale was not when
     * its hold ended (a price raised later) and one an earlier per-line credit
     * already paid on still wait for a person. (One on a parcel partly kept while
     * nobody has recorded how many units were never gets this far, D74.)
     *
     * @return array{0: StorefrontProfitStatus, 1: string}
     */
    protected function decideWholesaleShortfall(PartnerStorefrontProfit $profit, Order $order, bool $shortWhenItCounted): array
    {
        $payable = PartnerPayable::query()->where('order_id', $order->id)->first();

        if ($payable !== null) {
            return $payable->wasUndoneBySale()
                ? [StorefrontProfitStatus::ReviewRequired, 'negative_profit']
                : [StorefrontProfitStatus::NoProfit, 'wholesale_shortfall'];
        }

        return $shortWhenItCounted && $profit->legacy_credited_amount->isZero()
            ? [StorefrontProfitStatus::Holding, 'wholesale_shortfall']
            : [StorefrontProfitStatus::ReviewRequired, 'negative_profit'];
    }

    /** What the order's edits left to give back of what was paid, where that has been decided. */
    protected function settledChanges(Order $order): Money
    {
        $total = RefundRequest::query()
            ->whereIn('status', [RefundStatus::Processed->value, RefundStatus::Rejected->value])
            ->whereIn('id', OrderRevisionAdjustment::query()
                ->where('kind', RevisionAdjustmentKind::RefundRequest->value)
                ->where('subject_type', (new RefundRequest)->getMorphClass())
                ->whereIn('order_revision_id', OrderRevision::query()->where('order_id', $order->id)->select('id'))
                ->select('subject_id'))
            ->sum('amount');

        return Money::fromDecimal((string) $total, Currency::from($order->currency_code));
    }

    /** When the 24 hours end: from the later of the delivery and the collection. */
    protected function holdEndsAt(PartnerStorefrontProfit $profit): ?CarbonImmutable
    {
        return $profit->delivered_at !== null && $profit->collected_at !== null
            ? $profit->delivered_at->max($profit->collected_at)->addHours(PartnerStorefrontProfit::HOLD_HOURS)
            : null;
    }

    /**
     * The wholesale prices in force when the hold ended, by order line. A line
     * whose hold ended before those were kept (delivered before D72) is judged on
     * the price its profit was last worked out on, else the one frozen on it when
     * it was placed (D86); null only when one of Banij's own lines has none.
     *
     * @param  list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>  $lines
     * @return Collection<int, Money|null>|null
     */
    protected function pricesAtHoldEnd(PartnerStorefrontProfit $profit, array $lines): ?Collection
    {
        $kept = PartnerStorefrontProfitLine::query()
            ->where('partner_storefront_profit_id', $profit->id)
            ->get(['order_item_id', 'hold_end_unit_price', 'wholesale_unit_price', 'currency_code'])
            ->keyBy('order_item_id');
        $prices = $kept->map(fn (PartnerStorefrontProfitLine $line) => $line->hold_end_unit_price);

        foreach ($lines as $line) {
            $id = $line['item']->id;

            if ($line['unit_cost'] === null || $prices->get($id) !== null) {
                continue;
            }

            $then = $kept->get($id)->wholesale_unit_price ?? $line['item']->calculated_wholesale_unit_price;

            if ($then === null) {
                return null;
            }

            $prices->put($id, $then);
        }

        return $prices;
    }

    /**
     * Whether all of a sale that was charged for has been undone: cancelled, or
     * the whole parcel came back and no case says which units, so all of them did.
     * Null while a case on it is open, when nothing that was charged moves.
     *
     * @param  list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>  $lines
     */
    protected function undone(Order $order, array $lines): ?bool
    {
        if ($order->cancelled_at !== null) {
            return true;
        }

        $cameBack = in_array($order->delivery_status, [OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded], true);
        $blocker = $this->blocker($order);

        if ($blocker !== null && ! ($cameBack && $blocker === 'delivery_reversed')) {
            return null;
        }

        return $cameBack && array_sum(array_column($lines, 'returned')) === 0;
    }

    /**
     * What was charged for a sale below its wholesale price follows the sale when
     * it is undone: cancelled, or units given back. While a case is still open
     * nothing moves, and a later wholesale price never does.
     */
    protected function followWithPayable(PartnerStorefrontProfit $profit, Order $order, ?bool $undone): void
    {
        if ($undone === null || PartnerPayable::query()->where('order_id', $order->id)->doesntExist()) {
            return;
        }

        $none = Money::zero(Currency::from($profit->currency_code));

        $owed = match (true) {
            $undone => $none,
            $profit->profit_amount === null => null,
            $profit->profit_amount->isNegative() => $profit->profit_amount->negated(),
            default => $none,
        };

        if ($owed !== null) {
            $this->payables->follow($order, $owed, __($order->cancelled_at !== null ? 'payables.reasons.cancelled' : 'payables.reasons.returned', ['order' => $order->reference]));
        }
    }

    /**
     * The order's Platform fee (D140), brought to what the sale comes to now. It is
     * taken when the sale is settled: its profit credited, the loss it left charged,
     * or nothing left once the fee was off. The rate it is taken at is then the order's
     * own. Before that nothing has been taken. After it, products that come back carry
     * their share of the fee with them.
     *
     * An order paid to the Partner's own gateway (D36) is not settled here: its fee
     * is part of what the Partner owes for it.
     *
     * @param  bool|null  $undone  see {@see undone()}
     */
    protected function followWithPlatformFee(PartnerStorefrontProfit $profit, Order $order, ?bool $undone = false, ?PartnerStorefrontProfitReversal $reversal = null): void
    {
        // Worked out without one: the order was paid before there was a Platform fee.
        if ($profit->formula_version < StorefrontProfitCalculator::PLATFORM_FEE_FORMULA || $profit->status === StorefrontProfitStatus::ReportedOnly) {
            return;
        }

        $credited = in_array($profit->status, [StorefrontProfitStatus::Released, StorefrontProfitStatus::Reversed], true);
        $payable = PartnerPayable::query()->where('order_id', $order->id)->first();
        $shortfall = $this->codShortfallCharge($order);
        $charged = $payable !== null || $shortfall !== null;

        // Nothing moves on a cost nobody can prove, nor while a case is open.
        if ($credited ? $profit->profit_amount === null : $undone === null) {
            return;
        }

        $taken = match (true) {
            $credited => true,
            $charged => $undone !== true,
            default => $profit->status === StorefrontProfitStatus::NoProfit && $profit->status_reason === 'zero_profit',
        };
        $figure = fn (string $key): Money => Money::fromDecimal($taken ? (string) ($profit->breakdown[$key] ?? '0') : '0', Currency::from($profit->currency_code));
        $fee = $taken
            ? $this->platformFeeRecords->handle($order, $figure('platform_fee_products'))
            : $this->platformFeeTerms->of($order);

        // Not settled, and never was: nothing was taken at any rate.
        if ($fee === null || ! $fee->exists) {
            return;
        }

        $stands = $figure('platform_fee');
        $back = $this->platformFees->taken($fee)->minus($stands);

        if ($back->isZero()) {
            return;
        }

        $transactionId = $back->isNegative()
            ? ($shortfall->wallet_transaction_id ?? $profit->wallet_transaction_id)
            : $reversal?->wallet_transaction_id;

        if ($back->isPositive() && $reversal === null && $payable === null && ($credited || $charged)) {
            try {
                $transactionId = $this->payFeeShare($profit, $order, $back, $shortfall, $undone === true);
            } catch (WalletOperationRefused) {
                // Not given back, so not recorded as given back: the next look at the order tries again.
                $this->log->channel('wallet')->warning('A Platform fee share could not be given back yet', ['profit' => $profit->public_id]);

                return;
            }
        }

        $this->platformFees->handle(
            fee: $fee,
            paymentMethod: (string) ($profit->breakdown['payment_method'] ?? $fee->payment_method),
            products: $figure('platform_fee_products'),
            stands: $stands,
            cause: match (true) {
                $back->isNegative() => PlatformFeeEntry::SETTLED,
                $order->cancelled_at !== null => PlatformFeeEntry::CANCELLED,
                $taken, in_array($order->delivery_status, [OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded], true) => PlatformFeeEntry::RETURNED,
                default => PlatformFeeEntry::REOPENED,
            },
            subject: $reversal ?? $payable ?? $shortfall ?? $profit,
            walletTransactionId: $transactionId,
        );
    }

    /**
     * Pay the fee's share on products that came back, where settling the return
     * did not carry it by taking back less: a product sold at a loss came back, or
     * the loss charged for cash the customer was let off stands (D55). Never more
     * than the Partner is short of what the sale now comes to.
     *
     * @return int|null the wallet transaction, or null when nothing was short
     *
     * @throws WalletOperationRefused
     */
    protected function payFeeShare(PartnerStorefrontProfit $profit, Order $order, Money $share, ?OrderDeliveryCharge $shortfall, bool $undone): ?int
    {
        $none = Money::zero($share->currency);
        $key = 'platform-fee-returned:'.$order->public_id.':';
        $steps = $order->platformFee?->entries()->count() ?? 0;
        $keys = [];

        for ($step = 1; $step <= $steps; $step++) {
            array_push($keys, $key.$step.':'.BalanceType::Withdrawable->value, $key.$step.':'.BalanceType::PlatformCredit->value);
        }

        // What earlier returns were paid this way already.
        $before = WalletTransaction::query()->whereIn('idempotency_key', $keys)->get();
        $paid = $before->reduce(fn (Money $sum, WalletTransaction $paid): Money => $sum->plus($paid->amount), $none);

        $comesTo = $undone ? $none : ($profit->profit_amount?->minus($profit->legacy_credited_amount) ?? $none);
        $comesTo = $shortfall === null && $comesTo->isNegative() ? $none : $comesTo;
        $has = $profit->creditedTotal()->minus($profit->claimedTotal())->minus($shortfall->amount ?? $none)->plus($paid);
        $short = $comesTo->minus($has);
        $pay = $share->lessThan($short) ? $share : $short;

        if (! $pay->isPositive()) {
            return null;
        }

        $reason = __('platform_fee.ledger.returned_reason', ['order' => $order->reference]);

        if ($profit->wallet_transaction_id !== null) {
            return $this->payTopUp($profit, $order, $pay, $reason)->wallet_transaction_id;
        }

        // As the kinds of money the loss was charged from; one still owed took none.
        $charge = $shortfall?->wallet_transaction_id === null ? null : WalletTransaction::query()->find($shortfall->wallet_transaction_id);
        $withdrawable = $charge === null ? $none : $shortfall->amount
            ->minus($charge->platform_credit_amount)
            ->minus($before->reduce(fn (Money $sum, WalletTransaction $paid): Money => $sum->plus($paid->amount)->minus($paid->platform_credit_amount), $none));
        $asWithdrawable = $pay->lessThan($withdrawable) ? $pay : $withdrawable;
        $first = null;

        foreach ([[BalanceType::Withdrawable, $asWithdrawable], [BalanceType::PlatformCredit, $pay->minus($asWithdrawable)]] as [$kind, $part]) {
            if (! $part->isPositive()) {
                continue;
            }

            $transaction = $this->wallet->credit(
                $this->wallets->handle($profit->businessAccount, $pay->currency),
                LedgerTransactionType::ReturnAdjustment,
                $part,
                new PostingContext(
                    source: 'platform_fee',
                    description: __('platform_fee.ledger.returned', ['order' => $order->reference]),
                    idempotencyKey: $key.($steps + 1).':'.$kind->value,
                    reason: $reason,
                    direction: LedgerDirection::Credit,
                    correctsLedgerEntryId: $charge === null ? null : LedgerEntry::query()->where('wallet_transaction_id', $charge->id)->value('id'),
                ),
                $kind,
            );

            $first ??= $transaction->id;
        }

        return $first;
    }

    /**
     * What, if anything, keeps the profit from being credited now.
     */
    public function blocker(Order $order): ?string
    {
        if (in_array($order->delivery_status, [OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded], true)) {
            return 'delivery_reversed';
        }

        $openReturn = OrderReturn::query()
            ->where('order_id', $order->id)
            ->get(['id', 'status'])
            ->contains(fn (OrderReturn $return) => ! $return->status->isTerminal());

        if ($openReturn) {
            return 'return_open';
        }

        $openDamage = OrderDamage::query()
            ->where('order_id', $order->id)
            ->get(['id', 'status'])
            ->contains(fn (OrderDamage $damage) => $damage->status !== DamageStatus::Rejected && ! $damage->status->isDecided());

        if ($openDamage) {
            return 'damage_open';
        }

        if ($order->payment_id !== null && RefundRequest::query()
            ->where('payment_id', $order->payment_id)
            // One the gateway turned down can still be given back, so it is not over (D75).
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->exists()) {
            return 'refund_open';
        }

        return null;
    }

    /**
     * Anything this order's lines already earned through the earlier, per-line
     * settlement — credited once, and never again by this one.
     */
    protected function legacyCredited(Order $order, Currency $currency): Money
    {
        return OrderProceedsSettlement::query()
            ->where('order_id', $order->id)
            ->whereNotNull('wallet_transaction_id')
            ->get()
            ->reduce(
                fn (Money $sum, OrderProceedsSettlement $settlement) => $sum->plus(($settlement->reseller_earning ?? Money::zero($currency))->minus($settlement->reversed_amount ?? Money::zero($currency))),
                Money::zero($currency),
            );
    }

    /** Whether this order's COD shortfall has already been charged to the Partner (D55). */
    protected function codShortfallCharged(Order $order): bool
    {
        return $this->codShortfallCharge($order) !== null;
    }

    protected function codShortfallCharge(Order $order): ?OrderDeliveryCharge
    {
        /** @var OrderDeliveryCharge|null $charge */
        $charge = OrderDeliveryCharge::query()->codShortfall()->where('order_id', $order->id)->first();

        return $charge;
    }

    /**
     * Charge the Partner what a sale below its wholesale price left missing
     * (D72): taken from the wallet, and whatever it cannot carry stays owed.
     */
    protected function chargeWholesaleShortfall(PartnerStorefrontProfit $profit, Order $order, Money $amount): void
    {
        $payable = $this->payables->raise($order, $amount, $this->shortfallDetails($order, $profit, $amount));

        $profit->transitionTo(StorefrontProfitStatus::NoProfit);
        $profit->forceFill(['status_reason' => 'wholesale_shortfall', 'failure_message' => null])->save();

        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.wholesale_shortfall_charged',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            after: ['order' => $order->reference, 'payable' => $payable->reference, 'amount' => $amount->toDecimal(), 'breakdown' => $profit->breakdown],
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
        ));

        $this->followWithPlatformFee($profit, $order);
    }

    /**
     * How the amount came about, kept as it was worked out: each product sold
     * below its wholesale price, the fees that were the Partner's, and what the
     * order's other products earned towards it.
     *
     * @return array{lines: list<array<string, mixed>>, breakdown: array<string, string>}
     */
    protected function shortfallDetails(Order $order, PartnerStorefrontProfit $profit, Money $amount): array
    {
        $below = Money::zero($amount->currency);
        $details = [];

        $prices = PartnerStorefrontProfitLine::query()
            ->where('partner_storefront_profit_id', $profit->id)
            ->get(['order_item_id', 'wholesale_unit_price', 'currency_code'])
            ->mapWithKeys(fn (PartnerStorefrontProfitLine $line) => [$line->order_item_id => $line->wholesale_unit_price]);

        foreach ($this->calculator->lines($order, unitPrices: $prices) as $line) {
            if ($line['basis'] !== PartnerStorefrontProfitLine::BASIS_WHOLESALE_PRICE || $line['cost'] === null || $line['profit']?->isNegative() !== true) {
                continue;
            }

            $item = $line['item'];
            $short = $line['profit']->negated();
            $below = $below->plus($short);
            $details[] = [
                'line' => $item->public_id,
                'product' => $item->product_name,
                'variant' => $item->variant_label,
                'sku' => $item->sku,
                'quantity' => $line['quantity'] - $line['returned'],
                'selling_unit_price' => $item->unit_price->toDecimal(),
                'wholesale_unit_price' => $line['unit_cost']?->toDecimal(),
                'wholesale_unit_price_when_sold' => $item->calculated_wholesale_unit_price?->toDecimal(),
                'sold_for' => $line['selling']->toDecimal(),
                'wholesale_total' => $line['cost']->toDecimal(),
                'shortfall' => $short->toDecimal(),
            ];
        }

        $fees = Money::fromDecimal((string) ($profit->breakdown['platform_fee'] ?? '0'), $amount->currency)
            ->plus(Money::fromDecimal((string) ($profit->breakdown['cod_charge'] ?? '0'), $amount->currency))
            ->plus(Money::fromDecimal((string) ($profit->breakdown['gateway_fee'] ?? '0'), $amount->currency));

        return [
            'lines' => $details,
            'breakdown' => [
                'below_wholesale' => $below->toDecimal(),
                'fees' => $fees->toDecimal(),
                'earned_on_other_products' => $below->plus($fees)->minus($amount)->toDecimal(),
                'total' => $amount->toDecimal(),
            ],
        ];
    }

    /**
     * Post the credit. Withdrawable money, under the order's own key.
     */
    protected function credit(PartnerStorefrontProfit $profit, Order $order): void
    {
        /** @var Money $amount */
        $amount = $profit->profit_amount?->minus($profit->legacy_credited_amount);

        if ($amount->isNegative() && $profit->status_reason === 'wholesale_shortfall') {
            $this->chargeWholesaleShortfall($profit, $order, $amount->negated());

            return;
        }

        // A reduced COD collection left the Partner below zero (D55): nothing is
        // credited, and what they owe is charged — from the wallet, or owed.
        if ($amount->isNegative()) {
            $this->deliveryCharges->handle(
                order: $order,
                kind: DeliveryChargeKind::CodShortfall,
                party: ChargeParty::Partner,
                amount: $amount->negated(),
                reason: __('storefront_profit.ledger.cod_shortfall', ['order' => $order->reference]),
                outcome: OrderDeliveryOutcome::currentFor($order),
                subject: 'profit',
            );

            $profit->transitionTo(StorefrontProfitStatus::NoProfit);
            $profit->forceFill(['status_reason' => 'cod_shortfall', 'failure_message' => null])->save();

            $this->audit->handle(new AuditEntry(
                action: 'storefront_profit.cod_shortfall_charged',
                actorType: 'system',
                auditableType: PartnerStorefrontProfit::class,
                auditableId: $profit->id,
                after: ['order' => $order->reference, 'amount' => $amount->negated()->toDecimal(), 'breakdown' => $profit->breakdown],
                accountId: $profit->business_account_id,
                module: PermissionModule::Order->value,
            ));

            $this->followWithPlatformFee($profit, $order);

            return;
        }

        $transaction = $this->wallet->credit(
            $this->wallets->handle($profit->businessAccount, Currency::from($profit->currency_code)),
            LedgerTransactionType::SalesCredit,
            $amount,
            new PostingContext(
                source: 'partner_storefront_profit',
                description: __('storefront_profit.ledger.credit', ['order' => $order->reference]),
                idempotencyKey: $profit->creditKey(),
            ),
            BalanceType::Withdrawable,
        );

        $profit->transitionTo(StorefrontProfitStatus::Released);
        $profit->forceFill([
            'status_reason' => null,
            'released_amount' => $amount,
            'released_at' => CarbonImmutable::now(),
            'wallet_transaction_id' => $transaction->id,
            'failure_message' => null,
        ])->save();

        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.released',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            after: [
                'order' => $order->reference,
                'amount' => $amount->toDecimal(),
                'selling' => $profit->selling_amount?->toDecimal(),
                'cost' => $profit->cost_amount?->toDecimal(),
                'delivered_at' => $profit->delivered_at?->toIso8601String(),
                'collected_at' => $profit->collected_at?->toIso8601String(),
                'release_at' => $profit->release_at?->toIso8601String(),
                'payment_method' => $profit->breakdown['payment_method'] ?? null,
                'delivery_charge' => $profit->breakdown['delivery_charge'] ?? null,
                'platform_fee' => $profit->breakdown['platform_fee'] ?? null,
                'platform_fee_percent' => $profit->breakdown['platform_fee_percent'] ?? null,
                'cod_charge' => $profit->breakdown['cod_charge'] ?? null,
                'cod_charge_percent' => $profit->cod_charge_percent,
                'gateway_fee' => $profit->breakdown['gateway_fee'] ?? null,
                'formula_version' => $profit->formula_version,
                'wallet_transaction_id' => $transaction->id,
            ],
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
        ));

        $this->followWithPlatformFee($profit, $order);

        $this->notifyPartner($profit, StorefrontProfitUpdated::RELEASED, $amount);
    }

    /**
     * After the credit: what the units now kept earn is all that may stay. The
     * rest comes back by a compensating debit, or is owed until it can.
     *
     * @return PartnerStorefrontProfitReversal|null what was taken back now, if anything
     */
    protected function takeBackWhatNoLongerStands(PartnerStorefrontProfit $profit, Order $order): ?PartnerStorefrontProfitReversal
    {
        $currency = Currency::from($profit->currency_code);
        $entitled = $profit->profit_amount === null
            ? null
            : $profit->profit_amount->minus($profit->legacy_credited_amount);

        if ($entitled === null) {
            // The cost can no longer be proven; nothing is taken on a guess.
            $profit->forceFill(['status_reason' => 'review_required_after_release']);

            return null;
        }

        if ($entitled->isNegative()) {
            $entitled = Money::zero($currency);
            $profit->forceFill(['status_reason' => 'negative_profit_after_release']);
        }

        $claimed = $profit->claimedTotal();

        $due = $profit->creditedTotal()->minus($claimed)->minus($entitled);

        if (! $due->isPositive()) {
            return null;
        }

        $sequence = $profit->reversals()->count() + 1;
        [$cause, $reason] = $this->reversalCause($profit, $order);

        // Nothing came back and nothing was cancelled: the excess is an older
        // formula's. That is corrected only by the dedicated, dry-run-first
        // `storefront-profit:repair-distributions`, never as a side effect.
        if ($cause === RepairStorefrontProfitDistributions::CAUSE) {
            return null;
        }

        /** @var PartnerStorefrontProfitReversal $reversal */
        $reversal = PartnerStorefrontProfitReversal::create([
            'partner_storefront_profit_id' => $profit->id,
            'currency_code' => $profit->currency_code,
            'amount' => $due,
            'status' => PartnerStorefrontProfitReversal::STATUS_OWED,
            'cause' => $cause,
            'idempotency_key' => 'partner-storefront-profit-reversal:'.$order->public_id.':'.$sequence,
            'reason' => $reason,
        ]);

        $this->postReversal($profit, $reversal);

        return $reversal;
    }

    /**
     * A partial delivery counted after its profit was credited (D74) that comes to a
     * loss, because less was paid than the kept units cost: the Partner owes it, as
     * they would have had it been counted in time (D65). Once.
     */
    protected function chargeLossCountedLate(PartnerStorefrontProfit $profit, Order $order): void
    {
        $outcome = OrderDeliveryOutcome::currentFor($order);
        $loss = $profit->profit_amount?->minus($profit->legacy_credited_amount);

        if ($loss?->isNegative() !== true || $outcome === null || ! $outcome->countedAfter($profit->released_at) || ! $outcome->hasApprovedCodAdjustment() || $this->codShortfallCharged($order)) {
            return;
        }

        $this->deliveryCharges->handle(
            order: $order,
            kind: DeliveryChargeKind::CodShortfall,
            party: ChargeParty::Partner,
            amount: $loss->negated(),
            reason: __('storefront_profit.ledger.cod_shortfall', ['order' => $order->reference]),
            outcome: $outcome,
            subject: 'profit',
        );
    }

    /**
     * Why a credited profit shrank: the order was cancelled, units came back,
     * a partial delivery was counted afterwards and less was paid for it (D74),
     * or — with none of them — the profit was credited under an older formula.
     *
     * @return array{0: string, 1: string} cause, reason
     */
    protected function reversalCause(PartnerStorefrontProfit $profit, Order $order): array
    {
        if ($order->cancelled_at !== null) {
            return ['cancellation', 'Units of this order came back after its profit was credited.'];
        }

        $unitsCameBack = PartnerStorefrontProfitLine::query()
            ->whereIn('order_item_id', $order->items()->select('id'))
            ->where('returned_quantity', '>', 0)
            ->exists();

        if ($unitsCameBack) {
            return ['return', 'Units of this order came back after its profit was credited.'];
        }

        $outcome = OrderDeliveryOutcome::currentFor($order);

        if ($outcome?->countedAfter($profit->released_at) === true && $outcome->hasApprovedCodAdjustment()) {
            return ['partial_delivery', 'Less was paid for this partly delivered order than its profit was credited on.'];
        }

        return [RepairStorefrontProfitDistributions::CAUSE, RepairStorefrontProfitDistributions::REASON];
    }

    /**
     * Debit an owed reversal from withdrawable money — the kind the profit was
     * credited as — or leave it owed when the Wallet cannot carry all of it.
     */
    protected function postReversal(PartnerStorefrontProfit $profit, PartnerStorefrontProfitReversal $reversal): void
    {
        try {
            $transaction = $this->wallet->debit(
                $this->wallets->handle($profit->businessAccount, Currency::from($profit->currency_code)),
                LedgerTransactionType::ReturnAdjustment,
                $reversal->amount,
                new PostingContext(
                    source: 'partner_storefront_profit',
                    description: $reversal->cause === RepairStorefrontProfitDistributions::CAUSE
                        ? __('storefront_profit.ledger.formula_restatement', ['order' => $profit->order->reference])
                        : __('storefront_profit.ledger.reversal', ['order' => $profit->order->reference]),
                    idempotencyKey: $reversal->idempotency_key,
                    reason: $reversal->reason,
                    direction: LedgerDirection::Debit,
                    correctsLedgerEntryId: LedgerEntry::query()->where('wallet_transaction_id', $profit->wallet_transaction_id)->value('id'),
                ),
                BalanceType::Withdrawable,
            );
        } catch (WalletOperationRefused) {
            $this->log->channel('wallet')->warning('A Storefront profit reversal is owed: the Wallet cannot carry it yet', [
                'profit' => $profit->public_id,
                'reversal' => $reversal->public_id,
            ]);

            return;
        }

        $reversal->forceFill([
            'status' => PartnerStorefrontProfitReversal::STATUS_POSTED,
            'wallet_transaction_id' => $transaction->id,
            'posted_at' => CarbonImmutable::now(),
        ])->save();

        $profit->forceFill(['reversed_amount' => $profit->reversed_amount->plus($reversal->amount)]);

        if ($profit->reversed_amount->equals($profit->creditedTotal())) {
            $profit->transitionTo(StorefrontProfitStatus::Reversed);
        }

        $profit->save();

        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.reversed',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            after: [
                'order' => $profit->order->reference,
                'amount' => $reversal->amount->toDecimal(),
                'reversed_total' => $profit->reversed_amount->toDecimal(),
                'released' => $profit->creditedTotal()->toDecimal(),
            ],
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
        ));

        $this->notifyPartner($profit, StorefrontProfitUpdated::REVERSED, $reversal->amount);
    }

    /**
     * A technical failure: recorded on the profit, in its own transaction after
     * the failed one rolled back, for staff to retry.
     */
    protected function fail(int $profitId, Throwable $throwable): PartnerStorefrontProfit
    {
        $this->log->channel('wallet')->error('A Storefront profit could not be credited', [
            'profit' => $profitId,
            'error' => $throwable->getMessage(),
        ]);

        return $this->database->transaction(function () use ($profitId, $throwable) {
            /** @var PartnerStorefrontProfit $locked */
            $locked = PartnerStorefrontProfit::query()->lockForUpdate()->findOrFail($profitId);

            if (! $locked->status->isUnsettled()) {
                return $locked;
            }

            $before = $locked->status;

            if ($locked->status !== StorefrontProfitStatus::Failed) {
                $locked->transitionTo(StorefrontProfitStatus::Failed);
            }

            $locked->forceFill([
                'status_reason' => 'technical_failure',
                'attempts' => $locked->attempts + 1,
                'last_attempt_at' => CarbonImmutable::now(),
                'failure_message' => mb_substr(class_basename($throwable).': '.$throwable->getMessage(), 0, 500),
            ])->save();

            if ($before !== StorefrontProfitStatus::Failed) {
                $this->notifyStaff($locked);
            }

            return $locked;
        });
    }

    protected function announce(PartnerStorefrontProfit $profit, StorefrontProfitStatus $before): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.status_changed',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            before: ['status' => $before->value],
            after: [
                'status' => $profit->status->value,
                'reason' => $profit->status_reason,
                'profit' => $profit->profit_amount?->toDecimal(),
                'release_at' => $profit->release_at?->toIso8601String(),
            ],
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
        ));

        match ($profit->status) {
            // A loss is not a profit on its way: the Partner is told when it is charged.
            // One whose 24 hours are over already is credited by the next sweep, which says so.
            StorefrontProfitStatus::Holding => $profit->profit_amount?->isNegative() === true || $profit->release_at?->isPast() === true
                ? null
                : $this->notifyPartner($profit, StorefrontProfitUpdated::PENDING, $profit->profit_amount?->minus($profit->legacy_credited_amount)),
            StorefrontProfitStatus::ReviewRequired => $this->notifyStaff($profit),
            default => null,
        };
    }

    protected function notifyPartner(PartnerStorefrontProfit $profit, string $event, ?Money $amount): void
    {
        $owner = $profit->businessAccount->owner;

        if ($owner === null) {
            return;
        }

        $notification = new StorefrontProfitUpdated($profit, $event, $amount?->jsonSerialize());

        DB::afterCommit(fn () => $owner->notify($notification));
    }

    protected function notifyStaff(PartnerStorefrontProfit $profit): void
    {
        $permission = PermissionCatalogue::name(PermissionModule::Order, PermissionAction::Edit);

        $recipients = User::permission($permission)->get()
            ->merge(User::role(PlatformRole::SuperAdmin->value)->get())
            ->unique('id')
            ->filter(fn (User $user) => $user->hasPlatformAccess())
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $notification = new StorefrontProfitUpdated($profit, StorefrontProfitUpdated::REVIEW, $profit->profit_amount?->jsonSerialize());

        DB::afterCommit(fn () => Notification::send($recipients, $notification));
    }
}
