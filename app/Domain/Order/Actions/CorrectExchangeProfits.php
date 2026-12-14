<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Data\SensitiveActionRequest;
use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\SensitiveActionGuard;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Models\PartnerStorefrontProfitTopUp;
use App\Domain\Order\Queries\ExchangeProfitReview;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Give back what exchanges settled before the original sale stood took from
 * Partners (decided 2026-12-14, Project Owner: "report first, then decide",
 * then "build the correction with preview first").
 *
 * The preview is {@see ExchangeProfitReview}; this applies exactly what it
 * shows, and only when the figures the approver saw are still the figures
 * now. Per order, under its lock, worked out again:
 *
 *   1. an amount still owed and not yet taken is let go first (waived) — the
 *      Partner never paid it, so nothing is credited for it;
 *   2. what remains is credited to the Partner's withdrawable money as a
 *      top-up of the profit, so a later return on the order is still taken
 *      back correctly.
 *
 * Behind the password and two-factor rules of a wallet adjustment, with a
 * reason; audited. Once: a profit given back is no longer in the preview, and
 * every posting has its own key.
 */
class CorrectExchangeProfits
{
    public const MINIMUM_REASON = 10;

    public function __construct(
        protected ExchangeProfitReview $review,
        protected SensitiveActionGuard $guard,
        protected WalletService $wallet,
        protected OpenWallet $wallets,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @return array{orders: int, given: Money|null}
     *
     * @throws InvalidArgumentException when the reason is too short or the figures changed since the preview
     */
    public function handle(User $actor, string $reason, string $expectedTotal, int $expectedOrders, bool $passwordConfirmed, bool $twoFactorEnabled): array
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::MINIMUM_REASON) {
            throw new InvalidArgumentException(__('storefront_profit.exchange_review.correction.reason_required'));
        }

        $this->guard->authorize($actor, new SensitiveActionRequest(
            module: PermissionModule::Wallet,
            action: PermissionAction::AdjustWallet,
            reason: $reason,
            passwordConfirmed: $passwordConfirmed,
            twoFactorEnabled: $twoFactorEnabled,
        ));

        // The figures the approver saw must still be the figures now.
        $rows = array_values(array_filter($this->review->rows(), fn (array $row) => $row['give_back'] !== null));
        $total = $this->total($rows);

        if (count($rows) !== $expectedOrders || ($total?->toDecimal() ?? '0.00') !== $expectedTotal) {
            throw new InvalidArgumentException(__('storefront_profit.exchange_review.correction.changed'));
        }

        $given = null;
        $orders = 0;

        foreach ($rows as $row) {
            $amount = $this->correct($row['id'], $actor, $reason);

            if ($amount !== null) {
                $given = $given === null ? $amount : $given->plus($amount);
                $orders++;
            }
        }

        return ['orders' => $orders, 'given' => $given];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function total(array $rows): ?Money
    {
        $total = null;

        foreach ($rows as $row) {
            $amount = Money::fromDecimal($row['give_back']['amount'], Currency::from($row['give_back']['currency']));
            $total = $total === null ? $amount : $total->plus($amount);
        }

        return $total;
    }

    /**
     * One order's profit, under its lock, worked out again. Returns what was
     * given back — waived and credited — or null when nothing is due any more.
     */
    protected function correct(string $profitId, User $actor, string $reason): ?Money
    {
        return $this->database->transaction(function () use ($profitId, $actor, $reason): ?Money {
            /** @var PartnerStorefrontProfit $found */
            $found = PartnerStorefrontProfit::query()->where('public_id', $profitId)->firstOrFail();
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($found->order_id);
            /** @var PartnerStorefrontProfit $profit */
            $profit = PartnerStorefrontProfit::query()->with(['businessAccount', 'order'])->lockForUpdate()->findOrFail($found->id);

            $row = $this->review->rowFor($profit);
            $due = $row === null || $row['give_back'] === null
                ? null
                : Money::fromDecimal($row['give_back']['amount'], Currency::from($row['give_back']['currency']));

            if ($due === null || ! $due->isPositive()) {
                return null;
            }

            $remaining = $due;
            $waived = Money::zero($due->currency);

            // 1. What is still owed and was never taken is simply let go.
            foreach ($profit->reversals()->where('status', PartnerStorefrontProfitReversal::STATUS_OWED)->lockForUpdate()->orderByDesc('id')->get() as $owed) {
                if ($owed->amount->greaterThan($remaining)) {
                    continue;
                }

                $owed->forceFill([
                    'status' => PartnerStorefrontProfitReversal::STATUS_WAIVED,
                    'reason' => trim(($owed->reason ?? '').' '.__('storefront_profit.exchange_review.correction.waived_note', ['reason' => $reason])),
                ])->save();

                $remaining = $remaining->minus($owed->amount);
                $waived = $waived->plus($owed->amount);
            }

            // 2. The rest is credited, as a top-up of what stands.
            $credited = Money::zero($due->currency);

            if ($remaining->isPositive()) {
                $key = 'exchange-profit-correction:'.$order->public_id.':'.($profit->topUps()->count() + 1);

                $transaction = $this->wallet->credit(
                    $this->wallets->handle($profit->businessAccount, $due->currency),
                    LedgerTransactionType::SalesCredit,
                    $remaining,
                    new PostingContext(
                        source: 'partner_storefront_profit',
                        description: __('storefront_profit.exchange_review.correction.ledger', ['order' => $order->reference]),
                        idempotencyKey: $key,
                        reason: $reason,
                    ),
                    BalanceType::Withdrawable,
                );

                PartnerStorefrontProfitTopUp::create([
                    'partner_storefront_profit_id' => $profit->id,
                    'currency_code' => $profit->currency_code,
                    'amount' => $remaining,
                    'idempotency_key' => $key,
                    'wallet_transaction_id' => $transaction->id,
                    'reason' => $reason,
                    'created_at' => CarbonImmutable::now(),
                ]);

                $profit->forceFill(['topped_up_amount' => $profit->topped_up_amount->plus($remaining)]);
                $credited = $remaining;
            }

            // Given back after everything had been taken back: credited again.
            if ($profit->status === StorefrontProfitStatus::Reversed) {
                $profit->transitionTo(StorefrontProfitStatus::Released);
            }

            $profit->save();

            $this->audit->handle(new AuditEntry(
                action: 'storefront_profit.exchange_corrected',
                actorId: $actor->id,
                auditableType: PartnerStorefrontProfit::class,
                auditableId: $profit->id,
                after: [
                    'order' => $order->reference,
                    'exchanges' => $row['exchanges'],
                    'given_back' => $due->toDecimal(),
                    'waived' => $waived->toDecimal(),
                    'credited' => $credited->toDecimal(),
                ],
                reason: $reason,
                accountId: $profit->business_account_id,
                module: PermissionModule::Wallet->value,
                isSensitive: true,
            ));

            return $due;
        });
    }
}
