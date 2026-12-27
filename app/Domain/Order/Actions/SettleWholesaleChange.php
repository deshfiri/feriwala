<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\IssueInvoice;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Data\WholesaleChangePaymentQuote;
use App\Domain\Order\Data\WholesaleChangeQuote;
use App\Domain\Order\Data\WholesaleOrderMoney;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Money;

/**
 * The money of every change to a paid wholesale order (D71): one place, whatever
 * changed and whoever changed it.
 *
 * The new total is held against what the order really holds — everything paid
 * for it less everything given back — so however many things change at once there
 * is one charge or one refund for the difference, and anything already owed on
 * the order is settled with it. No difference, no entry.
 *
 *   - **More:** taken from the business's wallet, whole, through
 *     {@see WalletService}, which never lets a balance go below what may be
 *     spent. Recorded as a payment of its own for the order, so it can be
 *     refunded, invoiced and traced like the first one. What the wallet cannot
 *     cover is refused with the figures, and nothing changes — for staff exactly
 *     as for the business: there is no way to let an unpaid change through.
 *   - **Less:** given back to the wallet at once ({@see RefundWholesaleOrder}).
 *
 * Runs inside the caller's transaction, with the order locked.
 */
class SettleWholesaleChange
{
    public function __construct(
        protected WholesaleOrderPayments $payments,
        protected RecordPaymentFromQuote $record,
        protected RefundWholesaleOrder $refund,
        protected IssueInvoice $invoices,
        protected WalletService $wallets,
    ) {}

    /**
     * Where the order's money stands now, with its payments locked so two
     * changes never work from the same figures.
     *
     * @param  Payment|null  $making  the online payment the change being made was waiting for
     */
    public function standing(Order $order, ?Payment $making = null): WholesaleOrderMoney
    {
        return $this->payments->money($order, lock: true, making: $making);
    }

    /** What the business could spend from its wallet now. */
    public function spendable(Order $order): Money
    {
        return WalletPaymentMethod::spendable($order->businessAccount, $order->total) ?? Money::zero($order->total->currency);
    }

    /**
     * Take what the change adds from the wallet.
     *
     * @param  Payment|null  $paidOnline  what was already paid online for the same change
     *
     * @throws OrderRevisionRefused when the wallet cannot cover all of it
     */
    public function charge(Order $order, OrderRevision $revision, WholesaleChangeQuote $change, Money $due, User $actor, ?Payment $paidOnline = null): Payment
    {
        $wallet = WalletPaymentMethod::walletFor($order->businessAccount);
        $available = $this->spendable($order);

        if ($wallet === null || $due->greaterThan($available)) {
            throw OrderRevisionRefused::walletShort($due, $available);
        }

        $payment = $this->record->handle(
            account: $order->businessAccount,
            quote: $paidOnline === null
                ? WholesaleChangePaymentQuote::between($change, $due)
                : WholesaleChangePaymentQuote::shared($change, $paidOnline->amount, $due)['wallet'],
            purpose: PaymentPurpose::WholesaleAdjustment,
            idempotencyKey: 'wholesale-change:'.$revision->public_id,
            payable: $order,
        );
        $payment->forceFill(['gateway' => WalletPaymentMethod::NAME])->save();

        try {
            $debit = $this->wallets->debit(
                $wallet,
                LedgerTransactionType::WholesaleOrderDebit,
                $due,
                new PostingContext(
                    source: 'order',
                    description: __('wallet.pay.change_description', ['order' => $order->reference, 'number' => $revision->revision_number]),
                    // The key a refund of this payment looks its debit up by.
                    idempotencyKey: 'order-wallet-payment:'.$payment->reference,
                    // Shown on the business's own wallet: never what staff wrote for themselves.
                    reason: $revision->made_by === AmendWholesaleOrder::BY_PARTNER ? $revision->reason : null,
                    paymentId: $payment->id,
                    userId: $actor->id,
                ),
            );
        } catch (WalletOperationRefused) {
            // The balance moved, or the wallet is stopped, since it was read.
            throw OrderRevisionRefused::walletShort($due, $this->spendable($order));
        }

        $payment->transitionTo(PaymentStatus::Initiated);
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill([
            'gateway_reference' => $debit->reference,
            'initiated_at' => now(),
            'completed_at' => now(),
            'settled_amount' => $due,
            'expires_at' => null,
        ])->save();

        $this->invoices->handle($payment);

        return $payment;
    }

    /** The invoice of what was paid online, now that the change it paid for is made. */
    public function invoice(Payment $payment): void
    {
        $this->invoices->handle($payment);
    }

    /**
     * Give back what the change takes off, to the wallet.
     *
     * @param  PlatformFeePart|null  $fee  how much of it is the order's Platform fee (D140)
     * @return list<RefundRequest>
     */
    public function giveBack(Order $order, OrderRevision $revision, Money $amount, User $actor, bool $byAccount, ?PlatformFeePart $fee = null): array
    {
        return $this->refund->handle(
            $order,
            $amount,
            $revision->reason,
            $byAccount
                ? 'The business changed its order before processing; the difference went back to its wallet.'
                : 'Banij changed the order before it was sent; the difference went back to the business\'s wallet.',
            'wholesale-change:'.$revision->public_id,
            $actor,
            $fee,
        );
    }
}
