<?php

namespace App\Http\Controllers\Api\Mobile\V1\Receipts;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\PaymentReceipt;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingParties;
use App\Domain\Billing\Models\Payment;
use App\Domain\Settings\CompanyProfile;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Resources\Mobile\Receipts\ReceiptDetailResource;
use App\Http\Resources\Mobile\Receipts\ReceiptResource;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The business's own payment receipts (§26.4), the same as Finance → Receipts on the web.
 *
 * Every query starts from the signed-in person's account, so another business's
 * payment is simply not found (§31.3). Only money that actually arrived has a
 * receipt: a payment with no completion time is left out by the query, exactly
 * as {@see PaymentReceipt::forPayment()} refuses one.
 */
class ReceiptController extends MobileController
{
    use ResolvesBusinessAccount;

    public const PER_PAGE = 20;

    public function __construct(
        protected BillingParties $parties,
        protected CompanyProfile $company,
    ) {}

    /**
     * List receipts
     *
     * Newest payment first, 20 to a page (`?page=2` for the next). Each receipt carries its
     * number, the invoice it settles, the customer, the amount paid, the payment method and
     * the provider's transaction id, when it was paid, who received it, what is still due on
     * the invoice, and the payment's status. Money is `{amount, currency, formatted}` in flat Taka.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $account = $this->businessAccountFor($request);

        // The same party for every receipt in the list, so it is read once.
        $customer = $this->parties->customer($account);
        $banij = $this->company->details()['legal_name'];

        $payments = Payment::query()
            ->where('business_account_id', $account->id)
            ->whereNotNull('completed_at')
            ->with('invoice')
            ->orderByDesc('completed_at')
            // A stable tie-break: several payments can complete in the same second.
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (Payment $payment) => $this->receipt($payment, $account, $customer, $banij));

        return ReceiptResource::collection($payments);
    }

    /**
     * Show a receipt
     *
     * One receipt by its `id` from the list: every field the list gives, plus what the payment
     * was for (`purpose`), its `lines` (each with `is_deduction` for a discount), any processed
     * `refunds` with their `refunded_total`, and `settled` when the provider settled a different
     * figure. `404` for a payment that is not this account's, or one whose money never arrived.
     */
    public function show(Request $request, string $receipt): ReceiptDetailResource
    {
        $account = $this->businessAccountFor($request);

        $payment = Payment::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $receipt)
            ->whereNotNull('completed_at')
            ->with(['invoice', 'allocations'])
            ->firstOrFail();

        $document = PaymentReceipt::forPayment($payment);

        abort_if($document === null, 404);

        return new ReceiptDetailResource([
            ...$this->receipt($payment, $account, $this->parties->customer($account), $this->company->details()['legal_name']),
            'purpose' => $payment->purpose->value,
            'purpose_label' => $payment->purpose->label(),
            'lines' => $this->lines($payment, $document),
            'refunds' => $document->refunds,
            'refunded_total' => $document->refundedTotal,
            'settled' => $document->settled,
        ]);
    }

    /**
     * One receipt row, as {@see ReceiptResource} documents it.
     *
     * @param  array{name: string, contact: string|null, email: string|null, phone: string|null, address: list<string>}  $customer
     * @return array<string, mixed>
     */
    protected function receipt(Payment $payment, BusinessAccount $account, array $customer, string $banij): array
    {
        $gateway = $payment->gateway === null ? null : (string) $payment->gateway;
        $invoice = $payment->invoice;

        return [
            'id' => $payment->public_id,
            'receipt_number' => PaymentReceipt::numberFor($payment),
            'payment_reference' => $payment->reference,
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->public_id,
                'number' => $invoice->number,
            ],
            'customer' => $customer,
            'paid_amount' => $payment->amount,
            'payment_method' => $gateway,
            'payment_method_label' => $gateway === null ? null : BillingDocument::gatewayLabel($gateway),
            'transaction_id' => $payment->gateway_reference,
            'paid_at' => $payment->completed_at?->toIso8601String(),

            // A Partner-owned payment went to the Partner's own gateway (D36);
            // everything else was received by Banij as merchant of record (D12).
            'received_by' => $payment->isPartnerOwned() ? $account->name : $banij,
            'remaining_due' => $this->remainingDue($payment),
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            'status_tone' => $payment->status->tone(),
            'is_sandbox' => $payment->gateway_mode === 'sandbox',
        ];
    }

    /**
     * What the payment was for, component by component, as the receipt lists it.
     *
     * A payment recorded without components, such as a storefront order's, is
     * its own single line, as on the printed receipt, so the list is never empty.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lines(Payment $payment, PaymentReceipt $document): array
    {
        if ($document->lines !== []) {
            return $document->lines;
        }

        return [[
            'type' => $payment->purpose->value,
            'label' => $payment->purpose->label(),
            'amount' => $payment->amount->jsonSerialize(),
            'is_deduction' => false,
        ]];
    }

    /**
     * What the invoice this payment settles still wants, never below zero.
     *
     * A refund is money going back, not a debt, so it does not raise this.
     */
    protected function remainingDue(Payment $payment): Money
    {
        $nothing = Money::zero($payment->amount->currency);
        $invoice = $payment->invoice;

        if ($invoice === null) {
            return $nothing;
        }

        $due = $invoice->total->minus($payment->amount);

        return $due->isPositive() ? $due : $nothing;
    }
}
