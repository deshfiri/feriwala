<?php

namespace App\Domain\Notification\Website;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Take what an account owes for website SMS from its wallet (D42) — all of it
 * at once, as one line on the statement ("SMS notifications: 20 SMS").
 *
 * Runs after every SMS is sent and whenever money arrives in the wallet
 * (a top-up, a profit, a sale). When the wallet cannot cover everything owed,
 * it takes the oldest charges it can cover, still in one debit, and the rest
 * waits for the next money. Nothing is ever taken twice: under one lock per
 * account, every pending charge is marked with the transaction that took it,
 * and the debit carries its own idempotency key.
 */
class CollectSmsCharges
{
    public function __construct(
        protected DatabaseManager $database,
        protected WalletService $wallet,
        protected DistributedLock $lock,
    ) {}

    /**
     * @return array{collected: int, amount: string, still_owed: int}
     */
    public function forAccount(int $businessAccountId): array
    {
        try {
            return $this->lock->run(
                key: 'sms-charges:'.$businessAccountId,
                callback: fn () => $this->collect($businessAccountId),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            // Another collection for this account is running; it takes these too.
            return ['collected' => 0, 'amount' => '0.00', 'still_owed' => $this->owedCount($businessAccountId)];
        }
    }

    /**
     * @return array{collected: int, amount: string, still_owed: int}
     */
    protected function collect(int $businessAccountId): array
    {
        return $this->database->transaction(function () use ($businessAccountId): array {
            $pending = SmsMessageRecord::query()
                ->where('business_account_id', $businessAccountId)
                ->where('charge_status', RecordSmsCharge::PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($pending->isEmpty()) {
                return ['collected' => 0, 'amount' => '0.00', 'still_owed' => 0];
            }

            /** @var BusinessAccount|null $account */
            $account = BusinessAccount::query()->find($businessAccountId);
            $wallet = $account === null ? null : WalletPaymentMethod::walletFor($account);

            if ($account === null || $wallet === null) {
                return ['collected' => 0, 'amount' => '0.00', 'still_owed' => $pending->count()];
            }

            // The oldest charges the wallet can cover, together.
            $take = collect();
            $total = Money::zero(Currency::BDT);

            foreach ($pending as $sms) {
                $next = $total->plus(Money::fromDecimal((string) $sms->charge_amount, Currency::BDT));

                if (! WalletPaymentMethod::canCover($account, $next)) {
                    break;
                }

                $take->push($sms);
                $total = $next;
            }

            if ($take->isEmpty()) {
                return ['collected' => 0, 'amount' => '0.00', 'still_owed' => $pending->count()];
            }

            try {
                $transaction = $this->wallet->debit(
                    $wallet,
                    LedgerTransactionType::SmsChargeDebit,
                    $total,
                    new PostingContext(
                        source: 'website_sms',
                        description: (string) trans_choice('messaging.website.ledger.charge', $take->count(), ['count' => $take->count()]),
                        idempotencyKey: 'website-sms-charges:'.$businessAccountId.':'.$take->first()->id.'-'.$take->last()->id.':'.Str::ulid(),
                    ),
                );
            } catch (WalletOperationRefused) {
                return ['collected' => 0, 'amount' => '0.00', 'still_owed' => $pending->count()];
            }

            SmsMessageRecord::query()->whereKey($take->pluck('id'))->update([
                'charge_status' => RecordSmsCharge::COLLECTED,
                'wallet_transaction_id' => $transaction->id,
                'charged_at' => CarbonImmutable::now(),
            ]);

            return ['collected' => $take->count(), 'amount' => $total->toDecimal(), 'still_owed' => $pending->count() - $take->count()];
        });
    }

    /**
     * The safety net (hourly): every account that owes for SMS, in case a
     * collection after a credit did not run.
     */
    public function sweep(): int
    {
        $collected = 0;

        $accounts = SmsMessageRecord::query()
            ->where('charge_status', RecordSmsCharge::PENDING)
            ->distinct()
            ->pluck('business_account_id');

        foreach ($accounts as $accountId) {
            $collected += $this->forAccount((int) $accountId)['collected'];
        }

        return $collected;
    }

    protected function owedCount(int $businessAccountId): int
    {
        return SmsMessageRecord::query()->where('business_account_id', $businessAccountId)->where('charge_status', RecordSmsCharge::PENDING)->count();
    }
}
