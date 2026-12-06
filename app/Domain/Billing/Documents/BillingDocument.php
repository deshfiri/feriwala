<?php

namespace App\Domain\Billing\Documents;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\PaymentReceipt;
use App\Domain\Billing\Queries\InvoicePayload;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An invoice or a receipt laid out as one printable document.
 *
 * Both documents share a shape — issuer, customer, details, lines, totals,
 * notes — so one template draws both and they look like one family. Nothing is
 * calculated here: every figure is the server's own formatted amount from the
 * invoice or receipt payload, rendered as it came.
 */
class BillingDocument
{
    /**
     * Payment provider codes, as a person would write them.
     *
     * @var array<string, string>
     */
    protected const GATEWAYS = [
        'sslcommerz' => 'SSLCommerz',
        'bkash' => 'bKash',
        'nagad' => 'Nagad',
        'rocket' => 'Rocket',
        'stripe' => 'Stripe',
        'paypal' => 'PayPal',
        'wallet' => 'Banij wallet',
        'manual' => 'Manual payment',
    ];

    public function __construct(
        protected BillingParties $parties,
    ) {}

    /**
     * @param  array<string, mixed>  $invoice  {@see InvoicePayload::detail()}
     * @return array<string, mixed>
     */
    public function invoice(array $invoice, BusinessAccount $account, bool $embedLogo = false): array
    {
        $paid = (bool) $invoice['is_paid'];

        $totals = [
            ['label' => __('package.document.subtotal'), 'value' => $invoice['subtotal']['formatted'], 'grand' => false],
            ['label' => __('package.document.total'), 'value' => $invoice['total']['formatted'], 'grand' => true],
        ];

        if ($paid) {
            $totals[] = ['label' => __('package.document.amount_paid'), 'value' => $invoice['total']['formatted'], 'grand' => false];
            $totals[] = ['label' => __('package.document.balance_due'), 'value' => Money::zero(Currency::from($invoice['total']['currency']))->format(), 'grand' => false];
        } else {
            $totals[] = ['label' => __('package.document.balance_due'), 'value' => $invoice['total']['formatted'], 'grand' => false];
        }

        $details = [
            ['label' => __('package.document.invoice_number'), 'value' => $invoice['number'], 'mono' => true],
            ['label' => __('package.document.issue_date'), 'value' => $this->date($invoice['issued_at']), 'mono' => false],
            ['label' => __('package.document.description'), 'value' => $invoice['purpose_label'], 'mono' => false],
        ];

        if ($invoice['order']) {
            $details[] = ['label' => __('package.document.order'), 'value' => $invoice['order']['reference'], 'mono' => true, 'href' => route('wholesale.orders.show', $invoice['order']['id'])];
        }

        if ($invoice['payment_reference']) {
            $details[] = ['label' => __('package.document.payment_reference'), 'value' => $invoice['payment_reference'], 'mono' => true];
        }

        if ($invoice['paid_at']) {
            $details[] = ['label' => __('package.document.paid_on'), 'value' => $this->date($invoice['paid_at']), 'mono' => false];
        }

        return [
            'kind' => 'invoice',
            'title' => __('package.document.invoice'),
            'number' => $invoice['number'],
            'status' => $paid
                ? ['label' => __('package.document.paid'), 'tone' => 'paid']
                : ['label' => __('package.document.unpaid'), 'tone' => 'due'],
            'is_sandbox' => false,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => $this->parties->customer($account),
            'details' => $details,
            'lines' => $this->lines($invoice['lines'], $invoice['purpose_label'], $invoice['total']),
            'totals' => $totals,
            'tax' => array_map(fn (array $charge) => [
                'label' => __('package.document.tax_line', ['label' => $charge['label'], 'net' => $charge['net']['formatted']])
                    .($charge['is_inclusive'] ? ' · '.__('package.document.tax_included') : ''),
                'value' => $charge['tax']['formatted'],
            ], $invoice['tax']),
            'refunds' => [],
            'notes' => $paid ? [] : [__('package.document.unpaid_note')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receipt(PaymentReceipt $receipt, BusinessAccount $account, bool $embedLogo = false): array
    {
        $refunded = $receipt->refundedTotal !== null;

        $totals = [
            ['label' => __('package.document.amount_received'), 'value' => $receipt->amount['formatted'], 'grand' => true],
        ];

        if ($refunded) {
            $totals[] = ['label' => __('package.document.refunded_total'), 'value' => '−'.$receipt->refundedTotal['formatted'], 'grand' => false];
        }

        $notes = [];

        if ($receipt->isSandbox) {
            $notes[] = __('package.receipts.sandbox_notice');
        }

        if ($receipt->settled !== null) {
            $notes[] = __('package.receipts.settled_as', ['amount' => $receipt->settled['formatted']]);
        }

        $details = [
            ['label' => __('package.document.receipt_number'), 'value' => $receipt->number, 'mono' => true],
            ['label' => __('package.document.payment_date'), 'value' => $this->dateTime($receipt->paidAt), 'mono' => false],
            ['label' => __('package.document.description'), 'value' => $receipt->purpose, 'mono' => false],
            ['label' => __('package.document.method'), 'value' => self::gatewayLabel($receipt->gateway), 'mono' => false],
            ['label' => __('package.document.payment_reference'), 'value' => $receipt->paymentReference, 'mono' => true],
        ];

        if ($receipt->gatewayReference !== null && $receipt->gatewayReference !== '') {
            $details[] = ['label' => __('package.document.transaction_id'), 'value' => $receipt->gatewayReference, 'mono' => true];
        }

        return [
            'kind' => 'receipt',
            'title' => __('package.document.receipt'),
            'number' => $receipt->number,
            'status' => match (true) {
                $receipt->isSandbox => ['label' => __('package.document.test'), 'tone' => 'test'],
                $refunded => ['label' => __('package.document.refunded'), 'tone' => 'refunded'],
                default => ['label' => __('package.document.paid'), 'tone' => 'paid'],
            },
            'is_sandbox' => $receipt->isSandbox,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => $this->parties->customer($account),
            'details' => $details,
            'lines' => $this->lines($receipt->lines, $receipt->purpose, $receipt->amount),
            'totals' => $totals,
            'tax' => [],
            'refunds' => array_map(fn (array $refund) => [
                'label' => $refund['processed_at'] ? $this->date($refund['processed_at']) : '—',
                'value' => '−'.$refund['amount']['formatted'],
            ], $receipt->refunds),
            'notes' => $notes,
        ];
    }

    public static function gatewayLabel(string $gateway): string
    {
        return self::GATEWAYS[strtolower($gateway)] ?? ucfirst(str_replace(['_', '-'], ' ', $gateway));
    }

    /**
     * The itemised lines, or — for a payment recorded without any, such as a
     * storefront order's — the payment itself as its one line, so the table
     * is never empty.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $whole  the document's total, formatted by the server
     * @return list<array{label: string, value: string, deduction: bool}>
     */
    protected function lines(array $lines, string $purpose, array $whole): array
    {
        if ($lines === []) {
            return [['label' => $purpose, 'value' => (string) $whole['formatted'], 'deduction' => false]];
        }

        return array_values(array_map(fn (array $line) => [
            'label' => (string) $line['label'],
            'value' => ($line['is_deduction'] ? '−' : '').$line['amount']['formatted'],
            'deduction' => (bool) $line['is_deduction'],
        ], $lines));
    }

    protected function date(string $iso): string
    {
        return CarbonImmutable::parse($iso)->timezone((string) config('app.timezone'))->format('d M Y');
    }

    protected function dateTime(CarbonImmutable $at): string
    {
        return $at->timezone((string) config('app.timezone'))->format('d M Y, h:i A');
    }
}
