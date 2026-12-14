<?php

namespace App\Http\Resources\Mobile\Receipts;

use App\Domain\Billing\Data\PaymentReceipt;
use App\Http\Resources\Mobile\MoneyResource;
use Illuminate\Http\Request;

/**
 * One receipt in full: the list's fields, plus what the payment was for, its
 * lines, and any refunds that actually went back (§26.4).
 *
 * The lines and refunds come from {@see PaymentReceipt},
 * the same record the web receipt and its PDF are drawn from, so the three can
 * never disagree. Their money is already `{amount, currency, formatted}`.
 *
 * @property array<string, mixed> $resource
 */
class ReceiptDetailResource extends ReceiptResource
{
    /**
     * @return array{
     *     id: string,
     *     receipt_number: string,
     *     payment_reference: string,
     *     invoice: array{id: string, number: string}|null,
     *     customer: array{name: string, contact: string|null, email: string|null, phone: string|null, address: list<string>},
     *     paid_amount: MoneyResource,
     *     payment_method: string|null,
     *     payment_method_label: string|null,
     *     transaction_id: string|null,
     *     paid_at: string|null,
     *     received_by: string,
     *     remaining_due: MoneyResource,
     *     status: string,
     *     status_label: string,
     *     status_tone: string,
     *     is_sandbox: bool,
     *     purpose: string,
     *     purpose_label: string,
     *     lines: list<array{type: string, label: string, amount: array{amount: string, currency: string, formatted: string}, is_deduction: bool}>,
     *     refunds: list<array{amount: array{amount: string, currency: string, formatted: string}, processed_at: string|null}>,
     *     refunded_total: array{amount: string, currency: string, formatted: string}|null,
     *     settled: array{amount: string, currency: string, formatted: string}|null
     * }
     */
    public function toArray(Request $request): array
    {
        $receipt = $this->resource;

        return [
            ...parent::toArray($request),
            /** What the payment was for, e.g. `activation`, `website_order`. */
            'purpose' => $receipt['purpose'],
            'purpose_label' => $receipt['purpose_label'],
            /** What was paid for, component by component. A deduction (`is_deduction`) is subtracted. */
            'lines' => $receipt['lines'],
            /** Refunds that actually went back, oldest first. Empty when there were none. */
            'refunds' => $receipt['refunds'],
            /** The refunds added up; null when there were none. */
            'refunded_total' => $receipt['refunded_total'],
            /** What the provider settled, only when it differs from what was charged. */
            'settled' => $receipt['settled'],
        ];
    }
}
