<?php

namespace App\Domain\Billing\Documents;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\PaymentReceipt;
use App\Domain\Billing\Queries\InvoicePayload;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Support\Money\AmountInWords;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An invoice or a receipt laid out as one printable document.
 *
 * Both documents share a shape — issuer, customer, a band of key facts, the
 * other details, lines, totals, the total in words, notes — so one template
 * draws both on paper ({@see BillingPdf}) and one component draws both on
 * screen, and the two always say the same thing.
 *
 * Nothing is calculated here. Every figure is the invoice's or payment's own
 * stored amount, formatted. Amounts are written as plain figures
 * ("4,600.00") with the currency stated once, the way a business document
 * does — which also keeps them legible in any font, the Taka sign included.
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
        'eps' => 'EPS',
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
        $total = self::money($invoice['total']);
        $currency = $total->currency;

        $totals = [
            ['label' => __('package.document.subtotal'), 'value' => self::money($invoice['subtotal'])->format(false), 'grand' => false],
            ['label' => __('package.document.total'), 'value' => $total->format(false), 'grand' => true],
            ['label' => __('package.document.amount_paid'), 'value' => ($paid ? $total : Money::zero($currency))->format(false), 'grand' => false],
            ['label' => __('package.document.balance_due'), 'value' => ($paid ? Money::zero($currency) : $total)->format(false), 'grand' => false],
        ];

        $meta = [
            ['label' => __('package.document.issue_date'), 'value' => $this->date($invoice['issued_at']), 'mono' => false],
            $paid && $invoice['paid_at']
                ? ['label' => __('package.document.paid_on'), 'value' => $this->date((string) $invoice['paid_at']), 'mono' => false]
                : ['label' => __('package.document.payment_status'), 'value' => __('package.document.unpaid'), 'mono' => false],
            ['label' => __('package.document.payment_reference'), 'value' => $invoice['payment_reference'] ?: '—', 'mono' => true],
            ['label' => __('package.document.currency'), 'value' => $currency->value, 'mono' => false],
        ];

        $details = [
            ['label' => __('package.document.description'), 'value' => $invoice['purpose_label'], 'mono' => false],
        ];

        if ($invoice['order']) {
            $details[] = ['label' => __('package.document.order'), 'value' => $invoice['order']['reference'], 'mono' => true, 'href' => route('wholesale.orders.show', $invoice['order']['id'])];
        }

        return [
            'kind' => 'invoice',
            'title' => __('package.document.invoice'),
            'number_label' => __('package.document.invoice_number'),
            'number' => $invoice['number'],
            'status' => $paid
                ? ['label' => __('package.document.paid'), 'tone' => 'paid']
                : ['label' => __('package.document.unpaid'), 'tone' => 'due'],
            'is_sandbox' => false,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => $this->parties->customer($account),
            'customer_label' => __('package.document.billed_to'),
            'meta' => $meta,
            'details' => $details,
            'currency' => $currency->value,
            'lines' => $this->lines($invoice['lines'], $invoice['purpose_label'], $total),
            'totals' => $totals,
            'grand_total' => $total->format(false),
            'amount_in_words' => AmountInWords::for($total),
            'tax' => array_map(fn (array $charge) => [
                'label' => $charge['label'].($charge['is_inclusive'] ? ' · '.__('package.document.tax_included') : ''),
                'base' => self::money($charge['net'])->format(false),
                'value' => self::money($charge['tax'])->format(false),
            ], $invoice['tax']),
            'refunds' => [],
            'notes' => $paid ? [] : [__('package.document.unpaid_note')],
            'thanks' => __('package.document.thanks_invoice'),
            'generated_at' => $this->dateTime(CarbonImmutable::now()),
        ];
    }

    /**
     * A delivered storefront order's settlement statement for its Partner: what
     * the customer bought and paid, what Banij kept, and the Partner's profit
     * (D12, D34). Every figure is the one frozen on the order's profit record
     * ({@see StorefrontProfitSummary::present()}); nothing is worked out here.
     *
     * @param  array<string, mixed>  $profit  {@see StorefrontProfitSummary::present()}
     * @return array<string, mixed>
     */
    public function settlement(array $profit, Order $order, BusinessAccount $account, bool $embedLogo = false): array
    {
        /** @var array<string, mixed> $breakdown */
        $breakdown = $profit['breakdown'] ?? [];
        $amount = fn (string $key): ?Money => is_array($breakdown[$key] ?? null) ? self::money($breakdown[$key]) : null;
        $result = is_array($profit['profit'] ?? null) ? self::money($profit['profit']) : null;
        $currency = $result !== null ? $result->currency : Currency::from($order->currency_code);
        $paid = ($profit['settlement'] ?? null) === 'paid';
        $online = ($profit['payment_method'] ?? 'cod') === 'online';

        $lines = $order->items->map(fn (OrderItem $item) => [
            'label' => $item->product_name.' × '.$item->quantity,
            'value' => $item->line_total->format(false),
            'deduction' => false,
        ])->values()->all();

        if (($delivery = $amount('delivery')) !== null && $delivery->isPositive()) {
            $lines[] = ['label' => __('storefront_profit.statement.delivery_paid'), 'value' => $delivery->format(false), 'deduction' => false];
        }

        $less = fn (string $label, ?Money $value): ?array => $value !== null && $value->isPositive()
            ? ['label' => $label, 'value' => '−'.$value->format(false), 'grand' => false]
            : null;
        $gatewayFee = ($breakdown['gateway_fee_payer'] ?? null) === 'customer' ? null : $amount('gateway_fee');

        $totals = array_values(array_filter([
            ($collected = $amount('customer_collection')) !== null
                ? ['label' => __('storefront_profit.statement.customer_paid'), 'value' => $collected->format(false), 'grand' => false]
                : null,
            $less(__('storefront_profit.statement.product_cost'), $amount('cost')),
            $less(__('storefront_profit.statement.delivery_charge'), $amount('delivery')),
            $less(__('storefront_profit.statement.platform_fee', ['percent' => (string) ($breakdown['platform_fee_percent'] ?? '0')]), $amount('platform_fee')),
            // An order paid before the Platform fee has the COD fee instead (D140).
            $online
                ? $less(__('storefront_profit.statement.gateway_fee'), $gatewayFee)
                : $less(__('storefront_profit.statement.cod_charge', ['percent' => (string) ($breakdown['cod_charge_percent'] ?? '0')]), $amount('cod_charge')),
            ['label' => __('storefront_profit.statement.your_profit'), 'value' => $result?->format(false) ?? '—', 'grand' => true],
        ]));

        $prepaid = $amount('prepaid_cost');

        $meta = array_values(array_filter([
            // The Partner's own units were paid for when bought: shown, never deducted.
            $prepaid !== null && $prepaid->isPositive()
                ? ['label' => __('storefront_profit.statement.prepaid_cost'), 'value' => $prepaid->format(false), 'mono' => false]
                : null,
            $profit['delivered_at'] ?? null
                ? ['label' => __('storefront_profit.statement.delivered_on'), 'value' => $this->date((string) $profit['delivered_at']), 'mono' => false]
                : null,
            $paid && ($profit['released_at'] ?? null)
                ? ['label' => __('storefront_profit.statement.paid_on'), 'value' => $this->date((string) $profit['released_at']), 'mono' => false]
                : (($profit['release_at'] ?? null)
                    ? ['label' => __('storefront_profit.statement.pays_on'), 'value' => $this->date((string) $profit['release_at']), 'mono' => false]
                    : null),
            ['label' => __('storefront_profit.statement.payment'), 'value' => __('storefront_profit.statement.payment_'.($online ? 'online' : 'cod')), 'mono' => false],
            ['label' => __('package.document.currency'), 'value' => $currency->value, 'mono' => false],
        ]));

        return [
            'kind' => 'settlement',
            'title' => __('storefront_profit.statement.title'),
            'number_label' => __('storefront_profit.statement.order'),
            'number' => $order->reference,
            'status' => [
                'label' => (string) ($profit['status_label'] ?? ''),
                'tone' => $paid ? 'paid' : 'due',
            ],
            'is_sandbox' => false,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => $this->parties->customer($account),
            'customer_label' => __('storefront_profit.statement.for'),
            'meta' => $meta,
            'details' => array_values(array_filter([
                $order->website?->name ? ['label' => __('storefront_profit.statement.storefront'), 'value' => $order->website->name, 'mono' => false] : null,
                ['label' => __('storefront_profit.statement.order'), 'value' => $order->reference, 'mono' => true, 'href' => route('store-orders.show', $order->public_id)],
            ])),
            'currency' => $currency->value,
            'lines' => $lines,
            'totals' => $totals,
            'grand_total' => $result?->format(false) ?? '—',
            'amount_in_words' => $result !== null && ! $result->isNegative() ? AmountInWords::for($result) : '',
            'tax' => [],
            'refunds' => [],
            'notes' => array_values(array_filter([
                is_string($profit['description'] ?? null) ? $profit['description'] : null,
                is_string($profit['reason'] ?? null) ? $profit['reason'] : null,
            ])),
            'thanks' => __('storefront_profit.statement.thanks'),
            'generated_at' => $this->dateTime(CarbonImmutable::now()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receipt(PaymentReceipt $receipt, BusinessAccount $account, bool $embedLogo = false): array
    {
        $amount = self::money($receipt->amount);
        $refunded = $receipt->refundedTotal !== null;

        $totals = [
            ['label' => __('package.document.amount_received'), 'value' => $amount->format(false), 'grand' => true],
        ];

        if ($refunded) {
            $totals[] = ['label' => __('package.document.refunded_total'), 'value' => '−'.self::money($receipt->refundedTotal)->format(false), 'grand' => false];
        }

        $notes = [];

        if ($receipt->isSandbox) {
            $notes[] = __('package.receipts.sandbox_notice');
        }

        if ($receipt->settled !== null) {
            $settled = self::money($receipt->settled);
            $notes[] = __('package.receipts.settled_as', ['amount' => $settled->currency->value.' '.$settled->format(false)]);
        }

        $meta = [
            ['label' => __('package.document.payment_date'), 'value' => $this->dateTime($receipt->paidAt), 'mono' => false],
            ['label' => __('package.document.method'), 'value' => self::gatewayLabel($receipt->gateway), 'mono' => false],
            ['label' => __('package.document.payment_reference'), 'value' => $receipt->paymentReference, 'mono' => true],
            ['label' => __('package.document.currency'), 'value' => $amount->currency->value, 'mono' => false],
        ];

        $details = [
            ['label' => __('package.document.description'), 'value' => $receipt->purpose, 'mono' => false],
        ];

        if ($receipt->gatewayReference !== null && $receipt->gatewayReference !== '') {
            $details[] = ['label' => __('package.document.transaction_id'), 'value' => $receipt->gatewayReference, 'mono' => true];
        }

        return [
            'kind' => 'receipt',
            'title' => __('package.document.receipt'),
            'number_label' => __('package.document.receipt_number'),
            'number' => $receipt->number,
            'status' => match (true) {
                $receipt->isSandbox => ['label' => __('package.document.test'), 'tone' => 'test'],
                $refunded => ['label' => __('package.document.refunded'), 'tone' => 'refunded'],
                default => ['label' => __('package.document.paid'), 'tone' => 'paid'],
            },
            'is_sandbox' => $receipt->isSandbox,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => $this->parties->customer($account),
            'customer_label' => __('package.document.received_from'),
            'meta' => $meta,
            'details' => $details,
            'currency' => $amount->currency->value,
            'lines' => $this->lines($receipt->lines, $receipt->purpose, $amount),
            'totals' => $totals,
            'grand_total' => $amount->format(false),
            'amount_in_words' => AmountInWords::for($amount),
            'tax' => [],
            'refunds' => array_map(fn (array $refund) => [
                'label' => $refund['processed_at'] ? $this->date($refund['processed_at']) : '—',
                'value' => '−'.self::money($refund['amount'])->format(false),
            ], $receipt->refunds),
            'notes' => $notes,
            // A test payment confirms nothing, so it gets no "received in full" line.
            'thanks' => $receipt->isSandbox ? null : __('package.document.thanks_receipt'),
            'generated_at' => $this->dateTime(CarbonImmutable::now()),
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
     * @return list<array{label: string, value: string, deduction: bool}>
     */
    protected function lines(array $lines, string $purpose, Money $whole): array
    {
        if ($lines === []) {
            return [['label' => $purpose, 'value' => $whole->format(false), 'deduction' => false]];
        }

        return array_values(array_map(fn (array $line) => [
            'label' => (string) $line['label'],
            'value' => ($line['is_deduction'] ? '−' : '').self::money($line['amount'])->format(false),
            'deduction' => (bool) $line['is_deduction'],
        ], $lines));
    }

    /**
     * Back from the payload's `{amount, currency, formatted}` to the exact
     * amount it serialised, so it can be written without its symbol.
     *
     * @param  array<string, mixed>  $serialised
     */
    protected static function money(array $serialised): Money
    {
        return Money::fromDecimal((string) $serialised['amount'], Currency::from((string) $serialised['currency']));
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
