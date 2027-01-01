<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Integrations\Payment\Data\RefundResult;
use App\Support\Money\Money;
use LogicException;

/**
 * Give what a business paid for an order back to its wallet (§26.3).
 *
 * The wallet takes the place of a gateway for this one direction: the refund is
 * a new credit on the ledger, never an edit to the debit it answers.
 *
 * **Paid from the wallet**, what comes back is the kind that was spent. Platform
 * credit is returned up to what the payment took from platform credit, across every
 * refund against it, and the rest returns as withdrawable money — so a refund can
 * never turn money the account could withdraw into money it cannot, nor the other
 * way round.
 *
 * **Paid online**, all of it is withdrawable money (D34).
 *
 * Idempotent through each credit's key, derived from the refund request, so a
 * retried refund posts once.
 */
class RefundPaymentToWallet
{
    public function __construct(
        protected WalletService $wallets,
        protected OpenWallet $openWallet,
    ) {}

    /**
     * Whether what was not delivered of this order, all of it or a part, is refunded
     * into the business's wallet, however it was paid (D159): a wholesale order's is.
     */
    public static function takesUndelivered(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale;
    }

    /**
     * @param  Order|null  $for  the order, when the payment is not the one it was placed with (D71)
     */
    public function handle(Payment $payment, RefundRequest $request, ?Order $for = null): RefundResult
    {
        $wallet = $this->walletFor($payment, $request);
        $platformLeft = $this->platformCreditLeft($wallet, $payment, $request);

        $platformPart = $request->amount->greaterThan($platformLeft) ? $platformLeft : $request->amount;
        $withdrawablePart = $request->amount->minus($platformPart);

        $order = $for ?? Order::query()->where('payment_id', $payment->id)->first();
        $description = __('wallet.pay.refund_description', [
            'order' => $order instanceof Order ? $order->reference : $payment->reference,
        ]);

        $first = null;

        foreach ([
            [BalanceType::PlatformCredit, $platformPart],
            [BalanceType::Withdrawable, $withdrawablePart],
        ] as [$kind, $part]) {
            if (! $part->isPositive()) {
                continue;
            }

            $credit = $this->wallets->credit(
                $wallet,
                LedgerTransactionType::OrderRefundCredit,
                $part,
                new PostingContext(
                    source: 'refund',
                    description: $description,
                    idempotencyKey: 'order-refund:'.$request->public_id.':'.$kind->value,
                    paymentId: $payment->id,
                ),
                $kind,
            );

            $first ??= $credit;
        }

        return RefundResult::succeeded(
            gatewayRefundReference: (string) $first?->reference,
            amount: $request->amount,
            raw: ['wallet' => $wallet->public_id ?? null, 'paid_with' => $payment->gateway],
        );
    }

    protected function walletFor(Payment $payment, RefundRequest $request): Wallet
    {
        if (WalletPaymentMethod::is($payment->gateway)) {
            return Wallet::query()->where('business_account_id', $payment->business_account_id)->first()
                ?? throw new LogicException('A payment taken from a wallet has a wallet to go back to.');
        }

        $account = $payment->businessAccount ?? throw new LogicException('A payment refunded into a wallet has the business whose wallet it is.');

        // An account from before every account had a wallet is given one to be refunded into.
        return $this->openWallet->handle($account, $request->amount->currency);
    }

    /** How much of what the payment took from platform credit has not gone back yet: none of one paid online. */
    protected function platformCreditLeft(Wallet $wallet, Payment $payment, RefundRequest $request): Money
    {
        $zero = Money::zero($request->amount->currency);

        if (! WalletPaymentMethod::is($payment->gateway)) {
            return $zero;
        }

        $debit = WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('idempotency_key', 'order-wallet-payment:'.$payment->reference)
            ->first()
            ?? throw new LogicException('A payment taken from a wallet has the debit that took it.');

        $alreadyReturned = WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('payment_id', $payment->id)
            ->where('type', LedgerTransactionType::OrderRefundCredit)
            // Not what this same refund returned a moment ago: worked out again, the
            // split must come to the same, so its keys make it post once.
            ->where(fn ($query) => $query->whereNull('idempotency_key')->orWhere('idempotency_key', 'not like', 'order-refund:'.$request->public_id.':%'))
            ->get()
            ->reduce(fn (Money $sum, WalletTransaction $credit) => $sum->plus($credit->platform_credit_amount ?? $zero), $zero);

        $left = $debit->platform_credit_amount->minus($alreadyReturned);

        return $left->isNegative() ? $zero : $left;
    }
}
