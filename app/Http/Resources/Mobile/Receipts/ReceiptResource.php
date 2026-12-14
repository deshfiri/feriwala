<?php

namespace App\Http\Resources\Mobile\Receipts;

use App\Http\Controllers\Api\Mobile\V1\Receipts\ReceiptController;
use App\Http\Resources\Mobile\MoneyResource;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One payment receipt as the account holder sees it (§26.4).
 *
 * Built by {@see ReceiptController}
 * from stored, verified facts only. Never carries an internal note, a staff
 * remark, or a raw provider payload (§7.3, §42).
 *
 * @property array<string, mixed> $resource
 */
class ReceiptResource extends JsonResource
{
    public static $wrap = 'data';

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
     *     is_sandbox: bool
     * }
     */
    public function toArray(Request $request): array
    {
        $receipt = $this->resource;

        /** @var Money $paid */
        $paid = $receipt['paid_amount'];

        /** @var Money $due */
        $due = $receipt['remaining_due'];

        return [
            /** Public id of the payment (ULID). Opens the receipt in full at `/receipts/{id}`. */
            'id' => $receipt['id'],
            /** The number the receipt is issued under, e.g. `RCP-PAY-…`. Never changes. */
            'receipt_number' => $receipt['receipt_number'],
            /** The payment's own reference. */
            'payment_reference' => $receipt['payment_reference'],
            /** The invoice this payment settles; `id` opens it at `/invoices/{id}`. Null when none was issued. */
            'invoice' => $receipt['invoice'],
            /** Who paid: the business, its owner as contact, and the billing address on file. */
            'customer' => $receipt['customer'],
            /** What was received. */
            'paid_amount' => new MoneyResource($paid),
            /** The gateway's key, e.g. `bkash`, `sslcommerz`, `wallet`. */
            'payment_method' => $receipt['payment_method'],
            /** Ready to display, e.g. `bKash`. */
            'payment_method_label' => $receipt['payment_method_label'],
            /** The provider's own transaction id, for tracing a dispute. */
            'transaction_id' => $receipt['transaction_id'],
            /** When the money arrived (ISO 8601). */
            'paid_at' => $receipt['paid_at'],
            /** Banij's legal name, or the business's own for a payment taken on its own gateway. */
            'received_by' => $receipt['received_by'],
            /** What the invoice still wants after this payment. Never negative. */
            'remaining_due' => new MoneyResource($due),
            /** The payment's status: `paid`, or `partially_refunded` / `refunded` after a refund. */
            'status' => $receipt['status'],
            'status_label' => $receipt['status_label'],
            'status_tone' => $receipt['status_tone'],
            /** Taken in a provider's sandbox: not proof of real money. */
            'is_sandbox' => $receipt['is_sandbox'],
            //update is sandbox
            //update the nex code"
        
        ];
    }
}
