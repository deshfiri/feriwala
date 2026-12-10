<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Take back a delivery charge that no longer stands (D55): a corrected outcome,
 * or a charge put on the wrong party.
 *
 * The charge, its wallet transaction and its ledger entry stay as written. A
 * reversal row points at the charge. What the wallet took is given back by a
 * credit that points at the entry it answers, into the same kinds of money it
 * spent. A charge that moved no wallet money (owed, Banij's, recoverable) is
 * reversed in the accounting alone.
 *
 * Once: the reversal's key comes from the charge's, so a second request finds
 * the first.
 */
class ReverseDeliveryCharge
{
    public function __construct(
        protected WalletService $wallet,
        protected DatabaseManager $database,
    ) {}

    /** @return OrderDeliveryCharge|null the reversal row, or null when already answered */
    public function handle(OrderDeliveryCharge $charge, string $reason, ?User $actor = null): ?OrderDeliveryCharge
    {
        $key = 'reversal:'.$charge->idempotency_key;

        try {
            return $this->database->transaction(function () use ($charge, $reason, $actor, $key) {
                /** @var OrderDeliveryCharge $locked */
                $locked = OrderDeliveryCharge::query()->lockForUpdate()->findOrFail($charge->id);

                if ($locked->isReversal() || $locked->status === DeliveryChargeStatus::Reversed) {
                    return null;
                }

                $transactionId = $this->giveBack($locked, $reason, $actor, $key);

                $reversal = OrderDeliveryCharge::create([
                    'order_id' => $locked->order_id,
                    'order_delivery_outcome_id' => $locked->order_delivery_outcome_id,
                    'business_account_id' => $locked->business_account_id,
                    'kind' => $locked->kind,
                    'entry_type' => OrderDeliveryCharge::REVERSAL,
                    'reverses_charge_id' => $locked->id,
                    'party' => $locked->party,
                    'amount' => $locked->amount,
                    'currency_code' => $locked->currency_code,
                    'status' => $transactionId === null ? DeliveryChargeStatus::Reversed : DeliveryChargeStatus::Posted,
                    'wallet_transaction_id' => $transactionId,
                    'reason' => $reason,
                    'actor_id' => $actor?->id,
                    'idempotency_key' => $key,
                    'posted_at' => CarbonImmutable::now(),
                ]);

                $locked->forceFill(['status' => DeliveryChargeStatus::Reversed])->save();

                return $reversal;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Return what the wallet took, to the kinds of money it took it from.
     *
     * @return int|null the first credit's wallet transaction, or null when no wallet money moved
     */
    protected function giveBack(OrderDeliveryCharge $charge, string $reason, ?User $actor, string $key): ?int
    {
        if ($charge->wallet_transaction_id === null) {
            return null;
        }

        /** @var WalletTransaction $original */
        $original = WalletTransaction::query()->findOrFail($charge->wallet_transaction_id);
        $platform = $original->platform_credit_amount;
        $withdrawable = $charge->amount->minus($platform);
        $first = null;

        foreach ([[BalanceType::PlatformCredit, $platform], [BalanceType::Withdrawable, $withdrawable]] as [$kind, $part]) {
            /** @var Money $part */
            if (! $part->isPositive()) {
                continue;
            }

            $correctsEntry = LedgerEntry::query()
                ->where('wallet_transaction_id', $original->id)
                ->where('balance_type', $kind->value)
                ->orderBy('id')
                ->value('id');

            $credit = $this->wallet->credit(
                $original->wallet,
                LedgerTransactionType::ReturnAdjustment,
                $part,
                new PostingContext(
                    source: 'order_delivery',
                    description: 'Reversed — '.$charge->kind->label().' on '.$charge->order->reference,
                    idempotencyKey: $key.':'.$kind->value,
                    reason: $reason,
                    actorId: $actor?->id,
                    direction: LedgerDirection::Credit,
                    correctsLedgerEntryId: $correctsEntry,
                ),
                $kind,
            );

            $first ??= $credit->id;
        }

        return $first;
    }
}
