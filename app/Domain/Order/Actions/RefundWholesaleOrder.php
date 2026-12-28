<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\RefundPaymentToWallet;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Integrations\Payment\Data\RefundResult;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Give part or all of what a business paid for a wholesale order back to its
 * wallet, at once (D34 as amended 2026-12-14, D71) — the one place it is done,
 * whether the order is cancelled or a change makes it cost less.
 *
 * Out of the order's payments, newest first, so a later change's payment is
 * undone before the first one. From each payment never more than is left of it,
 * and the whole refund never more than the order holds: both are read under the
 * payments' own locks.
 *
 * Each part is a refund request, decided and processed on the spot, so the
 * payment says what went back and nothing else can refund it again. Paid from
 * the wallet, it returns as the kind it was spent from; paid online, it is
 * credited as withdrawable money. Every credit carries a key worked out from
 * `$key`, so a repeat posts nothing.
 *
 * The order's Platform fee was part of that money (D140). The caller says how much of
 * the refund is the fee, and each part carries its share.
 *
 * Runs inside the caller's transaction, with the order locked.
 */
class RefundWholesaleOrder
{
    public function __construct(
        protected WholesaleOrderPayments $payments,
        protected RefundableAmount $refundable,
        protected RefundPaymentToWallet $walletRefunds,
        protected ProcessRefund $refunds,
        protected WalletService $wallets,
        protected OpenWallet $openWallet,
    ) {}

    /**
     * @param  string  $key  what this refund is for, once
     * @param  string  $note  who decided it, and why it needed no review
     * @param  PlatformFeePart|null  $fee  how much of it is the order's Platform fee
     * @param  string  $why  why that part goes back, for the record
     * @return list<RefundRequest>
     */
    public function handle(Order $order, Money $amount, string $reason, string $note, string $key, ?User $actor, ?PlatformFeePart $fee = null, string $why = PlatformFeeEntry::CHANGED): array
    {
        $parts = [];
        $left = $amount;

        foreach ($this->payments->settled($order, lock: true) as $payment) {
            if (! $left->isPositive()) {
                break;
            }

            $from = $this->refundable->handle($payment);
            $from = $from->greaterThan($left) ? $left : $from;

            if (! $from->isPositive() || $payment->isPartnerOwned()) {
                continue;
            }

            $parts[] = [$payment, $from];
            $left = $left->minus($from);
        }

        if ($left->isPositive()) {
            throw new LogicException("Order {$order->reference} does not hold the {$amount->toDecimal()} it was asked to refund.");
        }

        $fees = $fee?->within($amount)?->among(array_column($parts, 1)) ?? [];

        return array_map(
            fn (array $part, int $position): RefundRequest => $this->refund($order, $part[0], $part[1], $reason, $note, $key.':'.$part[0]->reference, $actor, $fees[$position] ?? null, $why),
            $parts,
            array_keys($parts),
        );
    }

    /**
     * Everything left of one payment, whatever the order holds besides: money
     * that paid for a change which was never made (D71).
     */
    public function payment(Order $order, Payment $payment, string $reason, string $note, string $key): ?RefundRequest
    {
        $left = $this->refundable->handle(Payment::query()->lockForUpdate()->findOrFail($payment->id));

        return $left->isPositive() ? $this->refund($order, $payment, $left, $reason, $note, $key, null) : null;
    }

    protected function refund(Order $order, Payment $payment, Money $amount, string $reason, string $note, string $key, ?User $actor, ?PlatformFeePart $fee = null, string $why = PlatformFeeEntry::CHANGED): RefundRequest
    {
        $now = CarbonImmutable::now();

        $request = RefundRequest::create([
            'payment_id' => $payment->id,
            'business_account_id' => $payment->business_account_id,
            // "Send my stock to me" paid only its delivery charge.
            'allocation_type' => $order->shipsPartnerStock() ? AllocationType::DeliveryCharge : AllocationType::WholesaleGoods,
            'currency_code' => $amount->currency->value,
            'amount' => $amount,
            // Not the general refund rule for wholesale goods: an order changed or
            // cancelled before it is sent always refunds (D34, D71).
            'refundability' => Refundability::Always,
            'status' => RefundStatus::Requested,
            'reason' => $reason,
            'requested_by' => $actor?->id,
            ...($fee?->forRequest() ?? []),
        ]);

        $request->transitionTo(RefundStatus::Approved);
        $request->forceFill([
            'decided_by' => $actor?->id,
            'decided_at' => $now,
            'decision_note' => $note,
            'gateway' => WalletPaymentMethod::NAME,
            'idempotency_key' => $key,
            'submitted_at' => $now,
        ])->save();

        $result = WalletPaymentMethod::is($payment->gateway)
            ? $this->walletRefunds->handle($payment, $request, $order)
            : $this->creditWithdrawable($order, $payment, $request);

        return $this->refunds->apply($payment, $request, $result, $why);
    }

    /**
     * Money paid online comes back as withdrawable money in the wallet: a new
     * credit on the ledger, under a key, so a repeat posts once.
     */
    protected function creditWithdrawable(Order $order, Payment $payment, RefundRequest $request): RefundResult
    {
        // An account from before every account had a wallet is given one to be refunded into.
        $wallet = $this->openWallet->handle($order->businessAccount, $request->amount->currency);

        $credit = $this->wallets->credit(
            $wallet,
            LedgerTransactionType::OrderRefundCredit,
            $request->amount,
            new PostingContext(
                source: 'refund',
                description: __('wallet.pay.refund_description', ['order' => $order->reference]),
                idempotencyKey: 'order-refund:'.$request->public_id.':'.BalanceType::Withdrawable->value,
                paymentId: $payment->id,
            ),
            BalanceType::Withdrawable,
        );

        return RefundResult::succeeded(
            gatewayRefundReference: (string) $credit->reference,
            amount: $request->amount,
            raw: ['wallet' => $wallet->public_id, 'paid_with' => $payment->gateway],
        );
    }
}
