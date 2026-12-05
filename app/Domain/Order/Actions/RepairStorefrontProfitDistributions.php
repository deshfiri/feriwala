<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Data\StorefrontProfitRepairOptions;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Models\PartnerStorefrontProfitTopUp;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Models\Website;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Corrects every Storefront profit that was distributed under an older formula
 * (D40, amended 2026-11-29): `storefront-profit:repair-distributions`.
 *
 *     correct profit = frozen final selling price − frozen delivery charge
 *                      − frozen Partner base cost − tax not owned by the Partner
 *     correction     = correct profit − profit already distributed (net)
 *
 * Read from the order's own frozen figures and the profit's settlement record —
 * never today's catalogue price, delivery rate or Store setting. A line whose
 * cost only today's catalogue could supply is unresolved, not guessed.
 *
 *   - **Over-credited:** one compensating Withdrawable debit, as much as the
 *     Wallet can carry without going below zero; the rest is recorded owed and
 *     recovered by the existing owed-reversal sweep. The original credit is
 *     never touched.
 *   - **Under-credited:** one Withdrawable credit for the difference, at once —
 *     the order already served its 24 hours — and only for an order whose
 *     delivery and collection are proven.
 *   - **Already correct:** nothing.
 *   - **Unprovable:** `unresolved`, with the exact missing fact.
 *
 * **Dry run by default:** each profit is worked out in a transaction that is
 * always rolled back, so nothing is written. With `--apply`, each profit is one
 * transaction holding the order, the profit and the Wallet locked; its money
 * moves under `storefront-profit-formula-restatement:{order}:{version}`, which
 * can move money once per order per formula version, ever.
 *
 * @phpstan-type RepairRun object{id: int, public_id: string, checkpoint_profit_id: int|null, options: array<string, mixed>}
 * @phpstan-type RepairRow array{order: string, store: string|null, partner: string|null, old_formula: string, classification: string, reasons: list<string>, figures: array<string, string|null>, effects: array{credited: string, debited: string, owed: string}, failure: string|null}
 */
class RepairStorefrontProfitDistributions
{
    public const FORMULA_VERSION = 'wholesale-snapshot-v2';

    /** Profits not yet credited, rebuilt before they can release. */
    public const PENDING = [
        StorefrontProfitStatus::AwaitingFacts,
        StorefrontProfitStatus::Holding,
        StorefrontProfitStatus::Blocked,
        StorefrontProfitStatus::ReviewRequired,
        StorefrontProfitStatus::Failed,
    ];

    public const CAUSE = 'formula_restatement';

    public const REASON = 'Corrects the old Storefront profit formula (wholesale-snapshot-v2): final selling price less the frozen calculated wholesale price, the delivery charge and tax. This is not a product return.';

    /** @var list<string> */
    public const COUNTS = ['scanned', 'already_correct', 'over_credited', 'under_credited', 'pending_recalculated', 'unresolved', 'skipped', 'technical_failures'];

    /** @var list<string> */
    public const TOTALS = ['total_wallet_credit', 'total_wallet_debit', 'total_owed'];

    /** Open matters that settle the order's figures first; a repair waits for them. */
    protected const WAITS_FOR = ['return_open', 'damage_open', 'refund_open'];

    public function __construct(
        protected DatabaseManager $database,
        protected StorefrontProfitCalculator $calculator,
        protected SettleStorefrontProfit $settle,
        protected WalletService $wallet,
        protected OpenWallet $wallets,
        protected RecordAuditLog $audit,
        protected LogManager $log,
    ) {}

    /**
     * Record the reviewed calculated wholesale unit price for a central-stock
     * line placed before the snapshot existed: the order's only such line, or
     * the one `$lineNumber` names. Append-only: a different figure for a line
     * already recorded is a correction — a new row superseding the last, kept
     * with it — and only while the order's profit has not been credited. A
     * figure above what the line sold for is refused unless `$allowLoss`. A dry
     * run only says what it would record.
     *
     * @return array{order: string, line: int, unit_price: string, recorded: bool, corrected: bool}
     */
    public function backfill(string $reference, string $unitPrice, string $reason, string $evidence, bool $apply, ?int $lineNumber = null, bool $allowLoss = false): array
    {
        if (mb_strlen(trim($reason)) < 10 || trim($evidence) === '') {
            throw new InvalidArgumentException('A wholesale backfill needs --reason (at least 10 characters) and --reference.');
        }

        $unit = DecimalAmount::parse($unitPrice);

        /** @var Order|null $order */
        $order = Order::query()->where('reference', $reference)->where('source', OrderSource::Website->value)->first();

        if ($order === null) {
            throw new InvalidArgumentException("No Storefront order {$reference}.");
        }

        $lines = $order->items()->with('stockReservation')->orderBy('line_number')->get()
            ->filter(fn (OrderItem $item) => $item->stockReservation?->isPartnerSourced() !== true && $item->calculated_wholesale_unit_price === null);

        if ($lineNumber !== null) {
            $lines = $lines->filter(fn (OrderItem $item) => $item->line_number === $lineNumber);

            if ($lines->isEmpty()) {
                throw new InvalidArgumentException("Order {$reference} has no central-stock line {$lineNumber} without a wholesale snapshot.");
            }
        } elseif ($lines->count() !== 1) {
            throw new InvalidArgumentException($lines->isEmpty()
                ? "Order {$reference} has no central-stock line without a wholesale snapshot."
                : "Order {$reference} has {$lines->count()} central-stock lines without a wholesale snapshot (lines {$lines->pluck('line_number')->implode(', ')}); name each one as {$reference}:LINE:UNIT-PRICE.");
        }

        /** @var OrderItem $line */
        $line = $lines->first();

        if (! $allowLoss && $unit->greaterThan($line->unit_price)) {
            throw new InvalidArgumentException("{$unit->toDecimal()} is above what {$reference} line {$line->line_number} ({$line->product_name}) sold for, {$line->unit_price->toDecimal()} each. Check the figure; only if it really sold below its wholesale price, add --allow-loss.");
        }

        $latest = DB::table('order_item_wholesale_backfills')->where('order_item_id', $line->id)->orderByDesc('id')->first(['id', 'unit_price']);
        $same = $latest !== null && Money::fromDecimal((string) $latest->unit_price, Currency::from($line->currency_code))->equals($unit);

        if ($latest !== null && ! $same
            && PartnerStorefrontProfit::query()->where('order_id', $order->id)->first()?->creditedTotal()->isPositive() === true) {
            throw new InvalidArgumentException("The profit on {$reference} was already credited on {$latest->unit_price}; correcting it now needs a Wallet adjustment, which this does not make.");
        }

        $recorded = $apply && ! $same;

        if ($recorded) {
            $this->database->transaction(function () use ($order, $line, $unit, $reason, $evidence, $latest): void {
                DB::table('order_item_wholesale_backfills')->insert([
                    'public_id' => (string) Str::ulid(),
                    'order_item_id' => $line->id,
                    'order_id' => $order->id,
                    'supersedes_id' => $latest?->id,
                    'currency_code' => $line->currency_code,
                    'unit_price' => $unit->toDecimal(),
                    'reason' => trim($reason),
                    'reference' => trim($evidence),
                    'created_at' => now(),
                ]);

                $this->audit->handle(new AuditEntry(
                    action: $latest === null ? 'order.wholesale_snapshot_backfilled' : 'order.wholesale_snapshot_backfill_corrected',
                    actorType: 'system',
                    auditableType: OrderItem::class,
                    auditableId: $line->id,
                    before: $latest === null ? null : ['calculated_wholesale_unit_price' => (string) $latest->unit_price],
                    after: ['order' => $order->reference, 'line' => $line->line_number, 'calculated_wholesale_unit_price' => $unit->toDecimal(), 'reference' => trim($evidence)],
                    reason: trim($reason),
                    accountId: $order->business_account_id,
                    module: PermissionModule::Order->value,
                    isSensitive: true,
                ));
            });
        }

        return ['order' => $order->reference, 'line' => $line->line_number, 'unit_price' => $unit->toDecimal(), 'recorded' => $recorded, 'corrected' => $recorded && $latest !== null];
    }

    public static function keyFor(Order $order): string
    {
        return 'storefront-profit-formula-restatement:'.$order->public_id.':'.self::FORMULA_VERSION;
    }

    /**
     * @param  callable(string): void|null  $progress
     * @return array{run: string|null, counts: array<string, int|string>, rows: list<RepairRow>, report: array{json: string, csv: string}}
     */
    public function run(StorefrontProfitRepairOptions $options, ?callable $progress = null): array
    {
        $progress ??= fn (string $line) => null;
        $exportPath = $this->exportPath($options);
        $run = $this->openRun($options);
        $options = $run === null ? $options : StorefrontProfitRepairOptions::fromArray($run->options, $options);

        $counts = $this->emptyCounts();
        $rows = [];
        $processed = 0;

        foreach ($this->profits($options, $run) as $profitId) {
            if ($options->limit !== null && $processed >= $options->limit) {
                break;
            }

            $processed++;
            $row = $this->process($profitId, $options, $run);
            $rows[] = $row;
            $this->tally($counts, $row);

            $progress(sprintf(
                '%s  %s  %s  correct %s  distributed %s  %s%s',
                str_pad((string) $processed, 5, ' ', STR_PAD_LEFT),
                $row['order'],
                $row['classification'],
                $row['figures']['correct_profit'] ?? '-',
                $row['figures']['net_distributed'] ?? '-',
                $row['figures']['required'] ?? '-',
                $row['reasons'] === [] ? '' : ' ('.implode(', ', $row['reasons']).')',
            ));
        }

        if ($run !== null) {
            $counts = $this->runCounts($run->id);
            DB::table('storefront_profit_repair_runs')->where('id', $run->id)->update([
                'status' => (int) $counts['technical_failures'] > 0 ? 'failed' : 'completed',
                'counts' => json_encode($counts),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [
            'run' => $run?->public_id,
            'counts' => $counts,
            'rows' => $rows,
            'report' => $this->export($exportPath, $run?->public_id, $options, $counts, $rows),
        ];
    }

    /**
     * One profit, start to finish. Never throws: a failure is the row's result.
     *
     * @param  RepairRun|null  $run
     * @return RepairRow
     */
    public function process(int $profitId, StorefrontProfitRepairOptions $options, ?object $run = null): array
    {
        $connection = $this->database->connection();

        try {
            if (! $options->apply) {
                $connection->beginTransaction();

                try {
                    return $this->repair($profitId, apply: false, run: null);
                } finally {
                    $connection->rollBack();
                }
            }

            return $this->database->transaction(fn () => $this->repair($profitId, apply: true, run: $run));
        } catch (Throwable $throwable) {
            $profit = PartnerStorefrontProfit::query()->with('order')->find($profitId);
            $reference = $profit?->order->reference ?? (string) $profitId;

            $this->log->channel('wallet')->error('A Storefront profit distribution could not be repaired', [
                'order' => $reference,
                'error' => class_basename($throwable),
            ]);

            $row = $this->row($profit?->order, $profit, 'technical_failure', ['technical_failure'], [], mb_substr(class_basename($throwable).': '.$throwable->getMessage(), 0, 300));

            if ($run !== null && $profit !== null) {
                $this->record($run, $profit, $row, null);
            }

            return $row;
        }
    }

    /**
     * @param  RepairRun|null  $run
     * @return RepairRow
     */
    protected function repair(int $profitId, bool $apply, ?object $run): array
    {
        /** @var PartnerStorefrontProfit $unlocked */
        $unlocked = PartnerStorefrontProfit::query()->findOrFail($profitId);

        // The order first, then its profit: the same order every other profit
        // path takes, so two of them can never wait on each other.
        /** @var Order $order */
        $order = Order::query()->lockForUpdate()->findOrFail($unlocked->order_id);

        /** @var PartnerStorefrontProfit $profit */
        $profit = PartnerStorefrontProfit::query()->lockForUpdate()->findOrFail($profitId);
        $profit->setRelation('order', $order);

        $currency = Currency::from($profit->currency_code);
        $wallet = Wallet::query()
            ->where('business_account_id', $profit->business_account_id)
            ->where('currency_code', $currency->value)
            ->lockForUpdate()
            ->first();

        if (in_array($profit->status, self::PENDING, true) && ! $profit->creditedTotal()->isPositive()) {
            return $this->repairPending($order, $profit, $apply, $run);
        }

        [$classification, $reasons, $figures, $plan] = $this->evaluate($order, $profit, $wallet, $currency);

        $effects = ['credited' => '0.00', 'debited' => '0.00', 'owed' => '0.00'];
        $key = null;

        if ($apply && $plan !== null) {
            $key = self::keyFor($order);
            $effects = $plan['credit']->isPositive()
                ? $this->credit($order, $profit, $plan['credit'], $key)
                : $this->debit($order, $profit, $plan['debit'], $plan['owed'], $key, $figures);
        } elseif ($plan !== null) {
            $effects = ['credited' => $plan['credit']->toDecimal(), 'debited' => $plan['debit']->toDecimal(), 'owed' => $plan['owed']->toDecimal()];
        }

        $row = $this->row($order, $profit, $classification, $reasons, $figures, null, $effects);

        if ($apply && $run !== null) {
            $this->record($run, $profit, $row, $key);
        }

        return $row;
    }

    /**
     * A profit not yet credited: rebuilt from the frozen figures before it can
     * release, with no Wallet movement. An unproven cost leaves it in review.
     *
     * @param  RepairRun|null  $run
     * @return RepairRow
     */
    protected function repairPending(Order $order, PartnerStorefrontProfit $profit, bool $apply, ?object $run): array
    {
        $before = $profit->profit_amount?->toDecimal();
        $lines = $this->calculator->lines($order);
        $totals = $this->calculator->totals($order, $lines, StorefrontProfitCalculator::CURRENT_FORMULA);
        $after = $totals['profit']?->toDecimal();
        $missing = array_values(array_unique(array_filter(array_map(fn (array $line) => $line['unproven'], $lines))));

        $figures = [
            'final_selling_price' => $totals['selling']->toDecimal(),
            'delivery_charge' => $totals['delivery']->toDecimal(),
            'calculated_wholesale_price' => $totals['cost']?->toDecimal(),
            'tax_not_owned' => $totals['tax']->toDecimal(),
            'banij_fees' => $totals['fees']->toDecimal(),
            'correct_profit' => $after,
            'banij_receivable' => $totals['banij_receivable']?->toDecimal(),
            'pending_profit_before' => $before,
            'net_distributed' => '0.00',
            'required' => '0.00',
        ];

        [$classification, $reasons] = match (true) {
            $after === null => ['unresolved', $missing === [] ? ['missing_wholesale_snapshot'] : $missing],
            $after === $before => ['already_correct', []],
            default => ['pending_recalculated', ['pending_profit_'.($before ?? 'none').'_to_'.$after]],
        };

        // Rebuild the stored figures — and so the status, which an unproven
        // cost turns to review — only on --apply; a dry run never notifies.
        if ($apply && $classification !== 'already_correct') {
            $this->settle->recalculate($order);
            $profit->refresh();
        }

        $row = $this->row($order, $profit, $classification, $reasons, $figures, null);

        if ($apply && $run !== null) {
            $this->record($run, $profit, $row, null);
        }

        return $row;
    }

    /**
     * Works the figures out and decides, writing nothing.
     *
     * @return array{0: string, 1: list<string>, 2: array<string, string|null>, 3: array{credit: Money, debit: Money, owed: Money}|null}
     */
    protected function evaluate(Order $order, PartnerStorefrontProfit $profit, ?Wallet $wallet, Currency $currency): array
    {
        $zero = Money::zero($currency);
        $claimed = $profit->reversals()->get()->reduce(fn (Money $sum, PartnerStorefrontProfitReversal $reversal) => $sum->plus($reversal->amount), $zero);
        $net = $profit->creditedTotal()->plus($profit->legacy_credited_amount)->minus($claimed);
        $available = $wallet === null ? $zero : $this->debitable($wallet);

        $figures = [
            'net_distributed' => $net->toDecimal(),
            'available_withdrawable' => $available->toDecimal(),
        ];

        $unresolved = [];

        // Whose money it is: the order's own Partner, owner of the order's own Store.
        $storeOwner = Website::query()->whereKey($order->website_id)->value('business_account_id');

        if ($order->source !== OrderSource::Website
            || $profit->business_account_id !== $order->business_account_id
            || $storeOwner === null
            || (int) $storeOwner !== $order->business_account_id) {
            $unresolved[] = 'conflicting_settlement_owner';
        }

        if ($profit->review_hold === 'possible_duplicate') {
            $unresolved[] = 'duplicate_or_conflicting_settlement';
        }

        if ($profit->delivered_at === null) {
            $unresolved[] = 'unproven_delivered_quantity';
        }

        if ($profit->collected_at === null) {
            $unresolved[] = 'unproven_collection';
        }

        if ($order->delivery->isPositive() && $order->delivery_tax !== null && TaxMode::tryFrom((string) $order->delivery_tax_mode) === null) {
            $unresolved[] = 'missing_delivery_snapshot';
        }

        $lines = $this->calculator->lines($order);

        foreach ($lines as $line) {
            if ($line['cost'] === null || $line['basis'] === PartnerStorefrontProfitLine::BASIS_CATALOGUE_WHOLESALE_PRICE) {
                // No order-time wholesale value: never today's catalogue price.
                $unresolved[] = 'missing_wholesale_snapshot';
            }
        }

        // A credited profit is judged by the formula it was credited under.
        $totals = $this->calculator->totals($order, $lines, (int) $profit->formula_version);
        $returned = array_sum(array_map(fn (array $line) => $line['returned'], $lines));

        $figures += [
            'final_selling_price' => $totals['selling']->toDecimal(),
            'delivery_charge' => $totals['delivery']->toDecimal(),
            'calculated_wholesale_price' => $totals['cost']?->toDecimal(),
            'tax_not_owned' => $totals['tax']->toDecimal(),
            'banij_fees' => $totals['fees']->toDecimal(),
            'correct_profit' => $totals['profit']?->toDecimal(),
            'banij_receivable' => $totals['banij_receivable']?->toDecimal(),
            'units_returned' => (string) $returned,
        ];

        // Nothing came back, so the final selling price must be the frozen
        // customer total to the poisha: the proof it was read, not rebuilt.
        if ($returned === 0 && ! $totals['selling']->equals($order->total)) {
            $unresolved[] = 'missing_frozen_selling_price';
        }

        if ($totals['profit'] !== null && $totals['profit']->isNegative()) {
            $unresolved[] = 'negative_profit_requires_review';
        }

        if ($unresolved !== [] || $totals['profit'] === null) {
            return ['unresolved', array_values(array_unique($unresolved ?: ['missing_wholesale_snapshot'])), $figures, null];
        }

        $correction = $totals['profit']->minus($net);
        $figures['required'] = ($correction->isPositive() ? '+' : '').$correction->toDecimal();

        if ($correction->isZero()) {
            return ['already_correct', [], $figures, null];
        }

        if (DB::table('storefront_profit_repair_items')->where('idempotency_key', self::keyFor($order))->exists()) {
            // Repaired to this formula already; what changed since is the live
            // flows' to settle (a return, a cancellation), not this command's.
            return ['skipped', ['already_repaired_this_version'], $figures, null];
        }

        $blocker = $this->settle->blocker($order);

        if ($blocker !== null && in_array($blocker, self::WAITS_FOR, true)) {
            return ['skipped', [$blocker], $figures, null];
        }

        if ($profit->review_hold !== null) {
            return ['skipped', ['review_hold_'.$profit->review_hold], $figures, null];
        }

        if ($correction->isPositive()) {
            if ($blocker !== null) {
                return ['skipped', [$blocker], $figures, null];
            }

            if ($profit->status !== StorefrontProfitStatus::Released || $profit->wallet_transaction_id === null) {
                return ['unresolved', ['no_released_profit_credit'], $figures, null];
            }

            $figures['owed'] = '0.00';

            return ['under_credited', [], $figures, ['credit' => $correction, 'debit' => $zero, 'owed' => $zero]];
        }

        $excess = $correction->absolute();

        // Only what this profit itself credited can be taken back through it; an
        // excess sitting in an older per-line settlement needs a person.
        if ($excess->greaterThan($profit->creditedTotal()->minus($claimed))) {
            return ['unresolved', ['excess_in_legacy_settlement'], $figures, null];
        }

        $debit = $excess->greaterThan($available) ? $available : $excess;
        $owed = $excess->minus($debit);
        $figures['owed'] = $owed->toDecimal();

        return ['over_credited', [], $figures, ['credit' => $zero, 'debit' => $debit, 'owed' => $owed]];
    }

    /**
     * What a Withdrawable debit could take right now without refusal: free
     * withdrawable money that is also spendable, never below zero.
     */
    protected function debitable(Wallet $wallet): Money
    {
        $usable = $wallet->usableBalance();
        $free = $wallet->withdrawableFree();
        $smaller = $usable->lessThan($free) ? $usable : $free;

        return $smaller->isNegative() ? Money::zero($wallet->currency()) : $smaller;
    }

    /**
     * @return array{credited: string, debited: string, owed: string}
     */
    protected function credit(Order $order, PartnerStorefrontProfit $profit, Money $amount, string $key): array
    {
        $currency = Currency::from($profit->currency_code);

        /** @var BusinessAccount $account */
        $account = BusinessAccount::query()->findOrFail($profit->business_account_id);

        $transaction = $this->wallet->credit(
            $this->wallets->handle($account, $currency),
            LedgerTransactionType::SalesCredit,
            $amount,
            new PostingContext(
                source: 'partner_storefront_profit',
                description: __('storefront_profit.ledger.formula_restatement_credit', ['order' => $order->reference]),
                idempotencyKey: $key,
                reason: self::REASON,
            ),
            BalanceType::Withdrawable,
        );

        PartnerStorefrontProfitTopUp::create([
            'partner_storefront_profit_id' => $profit->id,
            'currency_code' => $profit->currency_code,
            'amount' => $amount,
            'idempotency_key' => $key,
            'wallet_transaction_id' => $transaction->id,
            'reason' => self::REASON,
            'created_at' => CarbonImmutable::now(),
        ]);

        $before = $profit->netCredited()->plus($profit->legacy_credited_amount);
        $profit->forceFill(['topped_up_amount' => $profit->topped_up_amount->plus($amount)])->save();

        $this->auditRestatement($order, $profit, $before, ['credited' => $amount->toDecimal()]);

        return ['credited' => $amount->toDecimal(), 'debited' => '0.00', 'owed' => '0.00'];
    }

    /**
     * @param  array<string, string|null>  $figures
     * @return array{credited: string, debited: string, owed: string}
     */
    protected function debit(Order $order, PartnerStorefrontProfit $profit, Money $debit, Money $owed, string $key, array $figures): array
    {
        $before = $profit->netCredited()->plus($profit->legacy_credited_amount);
        $correcting = LedgerEntry::query()->where('wallet_transaction_id', $profit->wallet_transaction_id)->value('id');

        if ($debit->isPositive()) {
            /** @var BusinessAccount $account */
            $account = BusinessAccount::query()->findOrFail($profit->business_account_id);

            /** @var PartnerStorefrontProfitReversal $reversal */
            $reversal = PartnerStorefrontProfitReversal::create([
                'partner_storefront_profit_id' => $profit->id,
                'currency_code' => $profit->currency_code,
                'amount' => $debit,
                'status' => PartnerStorefrontProfitReversal::STATUS_OWED,
                'cause' => self::CAUSE,
                'idempotency_key' => $key,
                'reason' => self::REASON,
            ]);

            $transaction = $this->wallet->debit(
                $this->wallets->handle($account, Currency::from($profit->currency_code)),
                LedgerTransactionType::ReturnAdjustment,
                $debit,
                new PostingContext(
                    source: 'partner_storefront_profit',
                    description: __('storefront_profit.ledger.formula_restatement', ['order' => $order->reference]),
                    idempotencyKey: $key,
                    reason: self::REASON,
                    direction: LedgerDirection::Debit,
                    correctsLedgerEntryId: $correcting === null ? null : (int) $correcting,
                ),
                BalanceType::Withdrawable,
            );

            $reversal->forceFill([
                'status' => PartnerStorefrontProfitReversal::STATUS_POSTED,
                'wallet_transaction_id' => $transaction->id,
                'posted_at' => CarbonImmutable::now(),
            ])->save();

            $profit->forceFill(['reversed_amount' => $profit->reversed_amount->plus($debit)]);
        }

        if ($owed->isPositive()) {
            // The Wallet cannot carry it now: owed, and taken by the existing
            // owed-reversal sweep as soon as it can — never a negative balance.
            PartnerStorefrontProfitReversal::create([
                'partner_storefront_profit_id' => $profit->id,
                'currency_code' => $profit->currency_code,
                'amount' => $owed,
                'status' => PartnerStorefrontProfitReversal::STATUS_OWED,
                'cause' => self::CAUSE,
                'idempotency_key' => $key.':owed',
                'reason' => self::REASON,
            ]);
        }

        if ($profit->status === StorefrontProfitStatus::Released
            && $profit->creditedTotal()->isPositive()
            && $profit->reversed_amount->equals($profit->creditedTotal())) {
            $profit->transitionTo(StorefrontProfitStatus::Reversed);
        }

        $profit->save();

        $this->auditRestatement($order, $profit, $before, [
            'debited' => $debit->toDecimal(),
            'owed' => $owed->toDecimal(),
            'available_withdrawable' => $figures['available_withdrawable'] ?? null,
        ]);

        return ['credited' => '0.00', 'debited' => $debit->toDecimal(), 'owed' => $owed->toDecimal()];
    }

    /**
     * @param  array<string, string|null>  $effect
     */
    protected function auditRestatement(Order $order, PartnerStorefrontProfit $profit, Money $before, array $effect): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'storefront_profit.formula_restated',
            actorType: 'system',
            auditableType: PartnerStorefrontProfit::class,
            auditableId: $profit->id,
            before: ['net_distributed' => $before->toDecimal()],
            after: [
                'order' => $order->reference,
                'formula_version' => self::FORMULA_VERSION,
                'cause' => self::CAUSE,
                ...$effect,
            ],
            reason: self::REASON,
            accountId: $profit->business_account_id,
            module: PermissionModule::Order->value,
            isSensitive: true,
        ));
    }

    /**
     * Previously distributed profits — credited through the profit, a top-up
     * or an older per-line settlement — in id order, after the checkpoint.
     *
     * @param  RepairRun|null  $run
     * @return Generator<int, int>
     */
    protected function profits(StorefrontProfitRepairOptions $options, ?object $run): Generator
    {
        $after = $run === null ? 0 : (int) $run->checkpoint_profit_id;
        $runId = $run?->id;

        do {
            $ids = PartnerStorefrontProfit::query()
                ->where('id', '>', $after)
                ->where(fn (Builder $query) => $query
                    ->where('released_amount', '>', 0)
                    ->orWhere('topped_up_amount', '>', 0)
                    ->orWhere('legacy_credited_amount', '>', 0)
                    ->orWhereIn('status', array_map(fn (StorefrontProfitStatus $status) => $status->value, self::PENDING)))
                ->whereHas('order', fn (Builder $order) => $order
                    ->where('source', OrderSource::Website->value)
                    ->when($options->order !== null, fn (Builder $query) => $query->where('reference', $options->order))
                    ->when($options->website !== null, fn (Builder $query) => $query->whereIn('website_id', Website::query()->where('public_id', $options->website)->select('id')))
                    ->when($options->from !== null, fn (Builder $query) => $query->where('placed_at', '>=', CarbonImmutable::parse((string) $options->from)->startOfDay()))
                    ->when($options->to !== null, fn (Builder $query) => $query->where('placed_at', '<=', CarbonImmutable::parse((string) $options->to)->endOfDay())))
                ->when($options->account !== null, fn (Builder $query) => $query->whereIn('business_account_id', BusinessAccount::query()->where('public_id', $options->account)->select('id')))
                ->when($runId !== null, fn (Builder $query) => $query->whereNotIn('id', DB::table('storefront_profit_repair_items')->where('storefront_profit_repair_run_id', $runId)->select('partner_storefront_profit_id')))
                ->orderBy('id')
                ->limit(50)
                ->pluck('id');

            foreach ($ids as $id) {
                yield (int) $id;
                $after = (int) $id;
            }
        } while ($ids->count() === 50);
    }

    /**
     * @return RepairRun|null
     */
    protected function openRun(StorefrontProfitRepairOptions $options): ?object
    {
        if ($options->resume !== null) {
            $stored = DB::table('storefront_profit_repair_runs')->where('public_id', $options->resume)->first();

            if ($stored === null || $stored->status === 'completed') {
                throw new RuntimeException("No unfinished repair run {$options->resume} to resume.");
            }

            if ($stored->formula_version !== self::FORMULA_VERSION) {
                throw new RuntimeException("Run {$options->resume} repairs to formula {$stored->formula_version}, not ".self::FORMULA_VERSION.'.');
            }

            DB::table('storefront_profit_repair_runs')->where('id', $stored->id)->update(['status' => 'running', 'updated_at' => now()]);

            return $this->runShape($stored);
        }

        if (! $options->apply) {
            return null;
        }

        $publicId = (string) Str::ulid();

        DB::table('storefront_profit_repair_runs')->insert([
            'public_id' => $publicId,
            'formula_version' => self::FORMULA_VERSION,
            'status' => 'running',
            'options' => json_encode($options->toArray()),
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->runShape(DB::table('storefront_profit_repair_runs')->where('public_id', $publicId)->sole());
    }

    /**
     * @return RepairRun
     */
    protected function runShape(object $stored): object
    {
        /** @var object{id: int|string, public_id: string, checkpoint_profit_id: int|string|null, options: string} $stored */
        return (object) [
            'id' => (int) $stored->id,
            'public_id' => $stored->public_id,
            'checkpoint_profit_id' => $stored->checkpoint_profit_id === null ? null : (int) $stored->checkpoint_profit_id,
            'options' => (array) json_decode($stored->options, true),
        ];
    }

    /**
     * @param  RepairRun  $run
     * @param  RepairRow  $row
     */
    protected function record(object $run, PartnerStorefrontProfit $profit, array $row, ?string $key): void
    {
        $moved = $row['effects']['credited'] !== '0.00' || $row['effects']['debited'] !== '0.00' || $row['effects']['owed'] !== '0.00';

        DB::table('storefront_profit_repair_items')->insertOrIgnore([
            'storefront_profit_repair_run_id' => $run->id,
            'partner_storefront_profit_id' => $profit->id,
            'order_id' => $profit->order_id,
            'business_account_id' => $profit->business_account_id,
            'formula_version' => self::FORMULA_VERSION,
            'classification' => $row['classification'],
            'reasons' => json_encode($row['reasons']),
            'figures' => json_encode($row['figures']),
            'currency_code' => $profit->currency_code,
            'credited_amount' => $row['effects']['credited'],
            'debited_amount' => $row['effects']['debited'],
            'owed_amount' => $row['effects']['owed'],
            'idempotency_key' => $moved ? $key : null,
            'failure_message' => $row['failure'],
            'processed_at' => now(),
        ]);

        DB::table('storefront_profit_repair_runs')->where('id', $run->id)->update(['checkpoint_profit_id' => $profit->id, 'updated_at' => now()]);
    }

    /**
     * @param  list<string>  $reasons
     * @param  array<string, string|null>  $figures
     * @param  array{credited: string, debited: string, owed: string}|array{}  $effects
     * @return RepairRow
     */
    protected function row(?Order $order, ?PartnerStorefrontProfit $profit, string $classification, array $reasons, array $figures, ?string $failure, array $effects = []): array
    {
        $breakdown = $profit === null ? [] : ($profit->breakdown ?? []);
        $formula = $breakdown['formula'] ?? null;

        return [
            'order' => $order === null ? '-' : $order->reference,
            'store' => $order === null ? null : Website::query()->whereKey($order->website_id)->value('public_id'),
            'partner' => $profit === null ? null : BusinessAccount::query()->whereKey($profit->business_account_id)->value('public_id'),
            'old_formula' => is_string($formula) ? $formula : 'none_recorded',
            'classification' => $classification,
            'reasons' => $reasons,
            'figures' => $figures,
            'effects' => $effects === [] ? ['credited' => '0.00', 'debited' => '0.00', 'owed' => '0.00'] : $effects,
            'failure' => $failure,
        ];
    }

    /**
     * @return array<string, int|string>
     */
    protected function emptyCounts(): array
    {
        return [...array_fill_keys(self::COUNTS, 0), ...array_fill_keys(self::TOTALS, '0.00')];
    }

    /**
     * @param  array<string, int|string>  $counts
     * @param  array{classification: string, effects: array{credited: string, debited: string, owed: string}}  $row
     */
    protected function tally(array &$counts, array $row): void
    {
        $counts['scanned'] = (int) $counts['scanned'] + 1;
        $bucket = $row['classification'] === 'technical_failure' ? 'technical_failures' : $row['classification'];
        $counts[$bucket] = (int) ($counts[$bucket] ?? 0) + 1;

        foreach (['total_wallet_credit' => 'credited', 'total_wallet_debit' => 'debited', 'total_owed' => 'owed'] as $total => $effect) {
            $counts[$total] = Money::fromDecimal((string) $counts[$total])->plus(Money::fromDecimal($row['effects'][$effect]))->toDecimal();
        }
    }

    /**
     * A resumed run's counts cover every profit it has finished, not only this sitting's.
     *
     * @return array<string, int|string>
     */
    protected function runCounts(int $runId): array
    {
        $counts = $this->emptyCounts();

        foreach (DB::table('storefront_profit_repair_items')->where('storefront_profit_repair_run_id', $runId)->get() as $item) {
            $this->tally($counts, [
                'classification' => (string) $item->classification,
                'effects' => [
                    'credited' => (string) $item->credited_amount,
                    'debited' => (string) $item->debited_amount,
                    'owed' => (string) $item->owed_amount,
                ],
            ]);
        }

        return $counts;
    }

    /**
     * Where the reports go on the private disk, without extension. A path the
     * caller gives must stay inside private storage.
     */
    protected function exportPath(StorefrontProfitRepairOptions $options): string
    {
        if ($options->export === null) {
            return 'reconciliation/storefront-profit-repair-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        }

        $path = trim(str_replace('\\', '/', $options->export), '/');
        $path = (string) preg_replace('/\.(json|csv)$/i', '', $path);

        if ($path === '' || str_contains($path, '..') || str_contains($options->export, ':') || str_starts_with($options->export, '/')) {
            throw new InvalidArgumentException('--export must be a relative path inside private storage, without "..".');
        }

        return $path;
    }

    /**
     * @param  array<string, int|string>  $counts
     * @param  list<RepairRow>  $rows
     * @return array{json: string, csv: string}
     */
    protected function export(string $path, ?string $run, StorefrontProfitRepairOptions $options, array $counts, array $rows): array
    {
        $disk = Storage::disk('local');

        $disk->put($path.'.json', (string) json_encode([
            'run' => $run,
            'apply' => $options->apply,
            'formula_version' => self::FORMULA_VERSION,
            'formula' => 'final_selling_price - calculated_wholesale_price - delivery_charge - tax_not_owned - banij_fees',
            'counts' => $counts,
            'rows' => $rows,
        ], JSON_PRETTY_PRINT));

        $csv = fopen('php://temp', 'r+');

        if ($csv === false) {
            throw new RuntimeException('Could not open a buffer for the CSV report.');
        }

        fputcsv($csv, [
            'order', 'store', 'partner', 'old_formula', 'final_selling_price', 'delivery_charge', 'calculated_wholesale_price', 'tax_not_owned',
            'correct_profit', 'net_distributed', 'required', 'available_withdrawable', 'would_be_owed', 'classification', 'reasons',
            'credited', 'debited', 'owed', 'failure',
        ]);

        foreach ($rows as $row) {
            $figures = $row['figures'];
            fputcsv($csv, [
                $row['order'], $row['store'], $row['partner'], $row['old_formula'],
                $figures['final_selling_price'] ?? '', $figures['delivery_charge'] ?? '', $figures['calculated_wholesale_price'] ?? '', $figures['tax_not_owned'] ?? '',
                $figures['correct_profit'] ?? '', $figures['net_distributed'] ?? '', $figures['required'] ?? '', $figures['available_withdrawable'] ?? '', $figures['owed'] ?? '',
                $row['classification'], implode('|', $row['reasons']),
                $row['effects']['credited'], $row['effects']['debited'], $row['effects']['owed'], $row['failure'],
            ]);
        }

        rewind($csv);
        $disk->put($path.'.csv', (string) stream_get_contents($csv));
        fclose($csv);

        return ['json' => $disk->path($path.'.json'), 'csv' => $disk->path($path.'.csv')];
    }
}
