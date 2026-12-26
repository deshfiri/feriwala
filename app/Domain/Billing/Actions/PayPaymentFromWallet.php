<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Pay a payment that is not an order's in full from the wallet (D139): a
 * package bought or moved up to.
 *
 * The wallet's twin of the gateway's settlement, the way {@see
 * \App\Domain\Order\Actions\PayOrderFromWallet} is for an order: under the
 * same per-payment lock the gateway's confirmation takes, inside one
 * transaction the payment is locked, the wallet debited (exactly once, by the
 * payment's key, so a refund finds it), and the payment marked paid. What the
 * payment is for then runs as it would for a payment the gateway confirmed.
 */
class PayPaymentFromWallet
{
    public function __construct(
        protected WalletService $wallets,
        protected SettlePayment $settlement,
        protected DistributedLock $lock,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return bool whether this call moved the money (false when it was already paid)
     *
     * @throws RuntimeException when the wallet cannot pay it, said in the payer's words
     */
    public function handle(Payment $payment, User $payer, LedgerTransactionType $type, string $description): bool
    {
        $paid = $this->lock->run(
            key: 'payment:settle:'.$payment->id,
            callback: fn () => $this->pay($payment, $payer, $type, $description),
            ttlSeconds: 30,
            waitSeconds: 10,
        );

        if ($paid === null) {
            return false;
        }

        // Outside the transaction and never allowed to undo the payment: the
        // money moved either way, and what it pays for is idempotent.
        $this->settlement->applyPurpose($paid);

        return true;
    }

    protected function pay(Payment $payment, User $payer, LedgerTransactionType $type, string $description): ?Payment
    {
        return $this->database->transaction(function () use ($payment, $payer, $type, $description) {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status->isSettled()) {
                return null;
            }

            if (! WalletPaymentMethod::is($locked->gateway)
                || ! in_array($locked->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true)
                // No deadline is a payment that does not run out; a passed one is closed.
                || ($locked->expires_at !== null && ! $locked->expires_at->isFuture())
                || ! $locked->amount->isPositive()) {
                throw new RuntimeException((string) __('wallet.pay.unavailable'));
            }

            $account = $locked->businessAccount()->firstOrFail();
            $wallet = WalletPaymentMethod::walletFor($account) ?? throw new RuntimeException((string) __('wallet.pay.no_wallet'));

            try {
                $debit = $this->wallets->debit(
                    $wallet,
                    $type,
                    $locked->amount,
                    new PostingContext(
                        source: 'package',
                        description: $description,
                        // The key a refund of a wallet payment finds its debit by.
                        idempotencyKey: 'order-wallet-payment:'.$locked->reference,
                        paymentId: $locked->id,
                        userId: $payer->id,
                    ),
                );
            } catch (WalletOperationRefused) {
                throw new RuntimeException((string) (WalletPaymentMethod::canCover($account, $locked->amount)
                    ? __('wallet.pay.unavailable')
                    : __('wallet.pay.insufficient')));
            }

            if ($locked->status === PaymentStatus::Draft) {
                $locked->transitionTo(PaymentStatus::Initiated);
            }

            $locked->transitionTo(PaymentStatus::Paid);

            $locked->forceFill([
                'gateway_reference' => $debit->reference,
                'completed_at' => now(),
                'settled_amount' => $locked->amount,
            ])->save();

            return $locked;
        });
    }
}
