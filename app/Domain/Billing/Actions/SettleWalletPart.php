<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Data\PaymentQuote;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\WalletTransactionStatus;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Part from the wallet, the rest online (D138): the wallet's part of a payment
 * the gateway takes, from beginning to end.
 *
 *   - **Set aside** when the online payment is made ({@see open()}): a payment
 *     of its own, from the wallet, for what the wallet covers, and that money
 *     reserved in the wallet so it cannot be spent twice while the payer is at
 *     the gateway.
 *   - **Spent** only when the online payment is confirmed ({@see spend()}), in
 *     the same transaction that marks it paid: the reservation becomes the debit,
 *     and the wallet part is paid.
 *   - **Given back** when the online payment fails, runs out of time or is
 *     cancelled ({@see giveBack()}): the reservation is released and the wallet
 *     part is cancelled.
 *
 * Not tied to what is bought: any payment that carries a wallet part goes
 * through here. Each step runs inside its caller's transaction and is safe to
 * repeat: a wallet part already spent or given back is left as it is.
 *
 * The reservation carries the key a refund of the wallet part looks its debit up
 * by ({@see RefundPaymentToWallet}), so the money goes back as the kind it was.
 */
class SettleWalletPart
{
    public function __construct(
        protected RecordPaymentFromQuote $payments,
        protected WalletService $wallets,
    ) {}

    /**
     * Record the wallet part of an online payment and set its money aside.
     *
     * @throws WalletOperationRefused when the wallet cannot set that much aside now
     */
    public function open(Payment $online, PaymentQuote $walletQuote, LedgerTransactionType $type, string $description): Payment
    {
        $wallet = Wallet::query()->where('business_account_id', $online->business_account_id)->first()
            ?? throw WalletOperationRefused::notPermitted();

        $part = $this->payments->handle(
            account: $online->businessAccount()->firstOrFail(),
            quote: $walletQuote,
            purpose: $online->purpose,
            idempotencyKey: 'wallet-part:'.$online->reference,
        );

        if ($part->wallet_claim_id !== null) {
            return $part;
        }

        $claim = $this->wallets->reserve($wallet, $type, $part->amount, new PostingContext(
            source: 'order',
            description: $description,
            // The key a refund of the wallet part finds its debit by.
            idempotencyKey: 'order-wallet-payment:'.$part->reference,
            paymentId: $part->id,
        ));

        $part->forceFill([
            'gateway' => WalletPaymentMethod::NAME,
            'gateway_mode' => null,
            'payable_type' => $online->payable_type,
            'payable_id' => $online->payable_id,
            'wallet_part_of_payment_id' => $online->id,
            'wallet_claim_id' => $claim->id,
            'expires_at' => $online->expires_at,
        ])->save();

        return $part;
    }

    /**
     * The wallet part of an online payment, when it has one.
     */
    public function of(Payment $online, bool $lock = false): ?Payment
    {
        return Payment::query()
            ->where('wallet_part_of_payment_id', $online->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * Whether the wallet part, if any, can still be spent: its money is still
     * set aside. A payment with no wallet part always can.
     */
    public function canSpend(Payment $online): bool
    {
        $part = $this->of($online);

        if ($part === null || $part->status->isSettled()) {
            return true;
        }

        return $part->status === PaymentStatus::Draft
            && WalletTransaction::query()->find($part->wallet_claim_id)?->status === WalletTransactionStatus::Pending;
    }

    /**
     * The online payment was confirmed: spend what was set aside.
     *
     * Inside the transaction that marks the online payment paid, so the one is
     * never paid without the other.
     *
     * @throws LogicException when the money set aside was already given back
     */
    public function spend(Payment $online): ?Payment
    {
        $part = $this->of($online, lock: true);

        if ($part === null || $part->status->isSettled()) {
            return $part;
        }

        /** @var WalletTransaction|null $claim */
        $claim = WalletTransaction::query()->lockForUpdate()->find($part->wallet_claim_id);

        if ($part->status !== PaymentStatus::Draft || $claim === null || $claim->status !== WalletTransactionStatus::Pending) {
            throw new LogicException('The wallet part of payment '.$online->reference.' was given back and cannot be spent.');
        }

        $this->wallets->capture($claim);

        $now = CarbonImmutable::now();

        $part->transitionTo(PaymentStatus::Initiated);
        $part->transitionTo(PaymentStatus::Paid);
        $part->forceFill([
            'gateway_reference' => $claim->reference,
            'initiated_at' => $now,
            'completed_at' => $now,
            'settled_amount' => $part->amount,
            'expires_at' => null,
        ])->save();

        return $part;
    }

    /**
     * The online payment will not be paid: give back what was set aside.
     */
    public function giveBack(Payment $online): void
    {
        $part = $this->of($online, lock: true);

        if ($part === null || $part->status !== PaymentStatus::Draft) {
            return;
        }

        /** @var WalletTransaction|null $claim */
        $claim = WalletTransaction::query()->lockForUpdate()->find($part->wallet_claim_id);

        if ($claim !== null && $claim->status === WalletTransactionStatus::Pending) {
            $this->wallets->release($claim);
        }

        $part->transitionTo(PaymentStatus::Cancelled);
        $part->forceFill(['cancelled_at' => CarbonImmutable::now()])->save();
    }
}
