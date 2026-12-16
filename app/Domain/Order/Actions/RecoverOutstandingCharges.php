<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\ReturnCharge;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Collect what Partners owe once their wallet can pay it (D55).
 *
 * Owed means a charge the wallet could not cover when it was raised: a delivery
 * outcome's charge, or a D35 return, exchange or damage charge. They are never
 * waived and never forced negative. This collects them, oldest first, each only
 * when the wallet can cover its whole amount — except what a sale below its
 * wholesale price left owing (D72), which is taken in part as money arrives.
 *
 * Runs on every wallet credit (top-ups, settlements, profits) and on a minute
 * sweep. Each charge is collected under its own key, inside a lock, so a credit
 * and the sweep meeting collect it once.
 */
class RecoverOutstandingCharges
{
    private const BATCH = 200;

    public function __construct(
        protected WalletService $wallet,
        protected DatabaseManager $database,
        protected SettleOutstandingReturnCharge $returnCharges,
        protected PartnerPayables $payables,
        protected LogManager $log,
    ) {}

    /**
     * @param  int|null  $businessAccountId  one account, or every account owing
     * @return int how many charges were collected
     */
    public function handle(?int $businessAccountId = null): int
    {
        $owed = collect()
            ->merge(OrderDeliveryCharge::query()
                ->where('entry_type', OrderDeliveryCharge::CHARGE)
                ->where('party', ChargeParty::Partner->value)
                ->where('status', DeliveryChargeStatus::Outstanding->value)
                ->when($businessAccountId !== null, fn ($query) => $query->where('business_account_id', $businessAccountId))
                ->orderBy('posted_at')->orderBy('id')->limit(self::BATCH)->get())
            ->merge(ReturnCharge::query()
                ->where('entry_type', ReturnCharge::CHARGE)
                ->where('status', ReturnChargeStatus::Outstanding->value)
                ->when($businessAccountId !== null, fn ($query) => $query->where('business_account_id', $businessAccountId))
                ->orderBy('posted_at')->orderBy('id')->limit(self::BATCH)->get())
            ->merge(PartnerPayable::query()
                ->owed()
                ->when($businessAccountId !== null, fn ($query) => $query->where('business_account_id', $businessAccountId))
                ->orderBy('created_at')->orderBy('id')->limit(self::BATCH)->get())
            ->sortBy(fn (OrderDeliveryCharge|ReturnCharge|PartnerPayable $owed) => ($owed instanceof PartnerPayable ? $owed->created_at : $owed->posted_at)->getTimestamp())
            ->values();

        $collected = 0;

        foreach ($owed as $charge) {
            try {
                $done = match (true) {
                    $charge instanceof PartnerPayable => $this->payables->recover($charge)->isPositive(),
                    $charge instanceof ReturnCharge => $this->returnCharges->handle($charge),
                    default => $this->settle($charge),
                };
            } catch (Throwable $throwable) {
                $this->log->warning('An owed charge could not be collected; the next sweep tries again.', [
                    'charge' => $charge->public_id,
                    'error' => $throwable->getMessage(),
                ]);

                continue;
            }

            if ($done) {
                $collected++;
            }
        }

        return $collected;
    }

    /** @return bool whether this call collected it */
    public function settle(OrderDeliveryCharge $charge): bool
    {
        return $this->database->transaction(function () use ($charge) {
            /** @var OrderDeliveryCharge $locked */
            $locked = OrderDeliveryCharge::query()->lockForUpdate()->findOrFail($charge->id);

            if ($locked->status !== DeliveryChargeStatus::Outstanding || $locked->isReversal()) {
                return false;
            }

            $account = $locked->businessAccount;
            $wallet = WalletPaymentMethod::walletFor($account);

            if ($wallet === null || ! WalletPaymentMethod::canCover($account, $locked->amount)) {
                return false;
            }

            try {
                $transaction = $this->wallet->debit(
                    $wallet,
                    $locked->kind->ledgerType(),
                    $locked->amount,
                    new PostingContext(
                        source: 'order_delivery',
                        description: $locked->kind->label().' — '.$locked->order->reference,
                        idempotencyKey: 'settle:'.$locked->idempotency_key,
                        reason: $locked->reason,
                    ),
                );
            } catch (WalletOperationRefused) {
                return false;
            }

            $locked->forceFill([
                'status' => DeliveryChargeStatus::Settled,
                'wallet_transaction_id' => $transaction->id,
                'settled_at' => CarbonImmutable::now(),
            ])->save();

            return true;
        });
    }
}
