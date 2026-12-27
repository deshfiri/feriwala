<?php

namespace App\Console\Commands;

use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * `php artisan storefront-profit:taken-back` — the storefront orders whose
 * cancellation staff took back ({@see ReinstateCancelledOrder}) while their profit
 * stayed cancelled, so their Partner was never paid (found 2026-12-27; an order taken
 * back since then opens its profit itself). Each is opened again and follows its facts
 * as any order does: paid when its 24 hours are over, waiting when it is not delivered,
 * and a loss is owed. Like any profit not paid yet it follows the wholesale price and the
 * Platform fee in force, so the report shows what it came to when it was cancelled too.
 *
 * Without `--apply` it changes nothing: each is worked out inside a transaction that is
 * rolled back, so the report shows exactly what `--apply` would do. One staff may have
 * settled by hand already is never settled here: it waits for them to say. One that
 * fails is left as it was, and the others go on. A repeat finds nothing left.
 */
class StorefrontProfitTakenBackCommand extends Command
{
    protected $signature = 'storefront-profit:taken-back {--apply : Open them again, and pay those that are due}';

    protected $description = 'List the storefront orders taken back after a cancellation whose Partner was never paid, and pay them (dry run unless --apply)';

    public function handle(SettleStorefrontProfit $settle, DatabaseManager $database): int
    {
        $apply = (bool) $this->option('apply');

        $missed = PartnerStorefrontProfit::query()
            ->where('status', StorefrontProfitStatus::Cancelled->value)
            ->where('status_reason', 'order_cancelled')
            ->whereHas('order', fn (Builder $order) => $order->whereNull('cancelled_at'))
            ->with(['order', 'businessAccount:id,name'])
            ->orderBy('id')
            ->get();

        $rows = [];
        $paid = 0;
        $failed = 0;
        $total = Money::zero(Currency::base());

        foreach ($missed as $profit) {
            // One transaction for each, so the minute sweep never pays one before it is
            // known whether staff have.
            $database->beginTransaction();

            try {
                if (! $settle->reopen($profit->order)) {
                    // Opened by another run since they were listed: that one's to report.
                    $database->rollBack();

                    continue;
                }

                $after = $settle->sync($profit->order) ?? $profit;
                $byHand = $this->settledByHand($after);
                $after = $byHand === null
                    ? $settle->release($after->id)
                    : $settle->placeReviewHold($after, 'possible_duplicate');
            } catch (Throwable $throwable) {
                $database->rollBack();
                $failed++;
                $rows[] = [...$this->firstColumns($profit), '—', 'failed, and left as it was: '.$throwable->getMessage()];

                continue;
            }

            $apply ? $database->commit() : $database->rollBack();

            $rows[] = [...$this->firstColumns($profit, $after), $after->profit_amount?->toDecimal() ?? '—', $this->outcome($after, $byHand)];

            if ($after->status === StorefrontProfitStatus::Released) {
                $paid++;
                $total = $total->plus($after->released_amount);
            }
        }

        if ($rows === []) {
            $this->components->info('No storefront order was taken back with its profit still cancelled.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Partner', 'Delivered', 'When cancelled', 'Now', $apply ? 'Outcome' : 'With --apply'], $rows);

        $this->components->info($apply
            ? sprintf('Paid %d of %d, %s in all.', $paid, count($rows), $total->toDecimal())
            : sprintf('%d of %d would be paid, %s in all. Nothing was changed: run with --apply to do it.', $paid, count($rows), $total->toDecimal()));

        if ($failed > 0) {
            $this->components->error(sprintf('%d failed and stayed as before. Once that is put right, run this again.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Whose it is, and as it was when it was cancelled; `$after` once it is open again.
     *
     * @return array{string, string, string, string}
     */
    protected function firstColumns(PartnerStorefrontProfit $profit, ?PartnerStorefrontProfit $after = null): array
    {
        return [
            $profit->order->reference,
            $profit->businessAccount->name,
            ($after ?? $profit)->delivered_at?->toDateString() ?? 'not yet',
            $profit->profit_amount?->toDecimal() ?? '—',
        ];
    }

    protected function outcome(PartnerStorefrontProfit $profit, WalletTransaction|PartnerPayable|null $byHand): string
    {
        $loss = $profit->profit_amount?->isNegative() === true;
        $why = __('storefront_profit.reasons.'.$profit->status_reason);
        $hand = $byHand === null ? '' : sprintf('for staff: %s of %s, made by hand, may already settle it',
            $byHand->reference, ($byHand instanceof PartnerPayable ? $byHand->original_amount : $byHand->amount)->toDecimal());

        return match (true) {
            $profit->status === StorefrontProfitStatus::Released => 'paid '.$profit->released_amount->toDecimal(),
            $profit->status === StorefrontProfitStatus::Holding => ($loss ? 'is charged on ' : 'is paid on ').$profit->release_at?->toDateTimeString(),
            $profit->status === StorefrontProfitStatus::NoProfit && $loss => 'the Partner owes '.$profit->profit_amount->negated()->toDecimal(),
            in_array($profit->status, [StorefrontProfitStatus::NoProfit, StorefrontProfitStatus::ReportedOnly], true) => 'nothing to pay: '.$why,
            $profit->delivered_at === null => 'is paid once it is delivered',
            $profit->status_reason === 'possible_duplicate' => 'waits '.$hand,
            default => 'waits: '.$why.($hand === '' ? '' : ' Then '.$hand),
        };
    }

    /**
     * What may have settled a delivered order already: money staff gave this Partner by
     * hand since it was placed, or for a loss money they took or a due they added. They
     * wrote what it was for in their own words, may have settled several orders at once,
     * and on another day's prices: so any at all makes the order wait for them.
     */
    protected function settledByHand(PartnerStorefrontProfit $profit): WalletTransaction|PartnerPayable|null
    {
        if ($profit->delivered_at === null || in_array($profit->status, [StorefrontProfitStatus::NoProfit, StorefrontProfitStatus::ReportedOnly], true)) {
            return null;
        }

        $loss = $profit->profit_amount?->isNegative() === true;
        $since = $profit->order->placed_at ?? $profit->order->created_at;

        $money = WalletTransaction::query()
            ->where('business_account_id', $profit->business_account_id)
            ->where('type', LedgerTransactionType::ManualAdjustment->value)
            ->where('source', 'manual')
            ->where('direction', ($loss ? LedgerDirection::Debit : LedgerDirection::Credit)->value)
            ->where('created_at', '>=', $since)
            ->oldest('id')
            ->first();

        return $money !== null || ! $loss ? $money : PartnerPayable::query()
            ->where('business_account_id', $profit->business_account_id)
            ->where('kind', PartnerPayable::MANUAL_DUE)
            ->where('created_at', '>=', $since)
            ->oldest('id')
            ->first();
    }
}
