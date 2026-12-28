<?php

namespace App\Domain\Supplier\Documents;

use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingParties;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Support\Money\AmountInWords;
use Carbon\CarbonImmutable;

/**
 * A vendor's purchase invoice laid out in the shape every Banij document has
 * ({@see BillingDocument}), so the same template draws it on paper and the
 * same component on screen (D131, release 4).
 *
 * Banij is named at the top, as the company that wrote it; the vendor is the
 * party that supplied the goods. Every figure is the invoice's own stored
 * amount, formatted; the Platform fee under it is the one kept when Banij paid
 * (D140), whatever was claimed back since.
 */
class SupplierPurchaseInvoiceDocument
{
    public function __construct(
        protected BillingParties $parties,
    ) {}

    /**
     * @param  bool  $forStaff  links point at the staff pages rather than the vendor's own
     * @return array<string, mixed>
     */
    public function for(SupplierPurchaseInvoice $invoice, bool $forStaff = false, bool $embedLogo = false): array
    {
        $invoice->loadMissing(['supplier', 'payable.platformFee', 'order', 'stockOrder', 'receipt']);
        $supplier = $invoice->supplier;
        $total = $invoice->total;
        $kept = $invoice->payable->platformFee;
        $fee = $kept !== null && $kept->amount->isPositive() ? $kept->amount : null;

        $item = $invoice->product_name.($invoice->variant_label ? ' · '.$invoice->variant_label : '');

        $details = array_values(array_filter([
            $invoice->order !== null
                ? ['label' => __('supplier.purchase_invoices.document.order'), 'value' => $invoice->order->reference, 'mono' => true]
                : null,
            $invoice->stockOrder !== null
                ? ['label' => __('supplier.purchase_invoices.document.stock_order'), 'value' => $invoice->stockOrder->reference, 'mono' => true]
                : null,
            [
                'label' => __('supplier.purchase_invoices.document.payable'),
                'value' => $invoice->payable->reference,
                'mono' => true,
                'href' => $forStaff
                    ? route('admin.supplier-payables.show', $invoice->payable->public_id)
                    : route('supplier.payables.show', $invoice->payable->public_id),
            ],
            $invoice->receipt !== null
                ? ['label' => __('supplier.purchase_invoices.document.checked_on'), 'value' => $this->date($invoice->receipt->decided_at), 'mono' => false]
                : null,
        ]));

        return [
            'kind' => 'purchase_invoice',
            'title' => __('supplier.purchase_invoices.document.title'),
            'number_label' => __('supplier.purchase_invoices.document.number'),
            'number' => $invoice->number,
            'status' => ['label' => __('supplier.purchase_invoices.document.paid'), 'tone' => 'paid'],
            'is_sandbox' => false,
            'issuer' => $this->parties->issuer($embedLogo),
            'customer' => [
                'name' => $supplier->business_name,
                'contact' => strcasecmp($supplier->contact_person_name, $supplier->business_name) === 0 ? null : $supplier->contact_person_name,
                'email' => $supplier->business_email ?? $supplier->email,
                'phone' => $supplier->business_phone ?? $supplier->mobile,
                'address' => trim($supplier->business_address) === '' ? [] : [trim((string) preg_replace('/\s*\R\s*/', ', ', $supplier->business_address))],
            ],
            'customer_label' => __('supplier.purchase_invoices.document.supplied_by'),
            'meta' => [
                ['label' => __('supplier.purchase_invoices.document.issue_date'), 'value' => $this->date($invoice->issued_at), 'mono' => false],
                ['label' => __('supplier.purchase_invoices.document.vendor_number'), 'value' => $supplier->reference, 'mono' => true],
                ['label' => __('supplier.purchase_invoices.document.wallet_reference'), 'value' => $invoice->settlement_reference, 'mono' => true],
                ['label' => __('package.document.currency'), 'value' => $invoice->currency_code, 'mono' => false],
            ],
            'details' => $details,
            'currency' => $invoice->currency_code,
            'lines' => [[
                'label' => __('supplier.purchase_invoices.document.line', [
                    'item' => $item,
                    'quantity' => number_format($invoice->quantity),
                    'rate' => $invoice->unit_rate->format(false),
                ]),
                'value' => $total->format(false),
                'deduction' => false,
            ]],
            'totals' => array_values(array_filter([
                ['label' => __('package.document.total'), 'value' => $total->format(false), 'grand' => true],
                $kept === null || $fee === null ? null : [
                    'label' => __('supplier.purchase_invoices.document.platform_fee', ['percent' => PlatformFeeRates::shown($kept->percent)]),
                    'value' => '−'.$fee->format(false),
                    'grand' => false,
                ],
                [
                    'label' => __('supplier.purchase_invoices.document.paid_to_wallet'),
                    'value' => ($fee === null ? $total : $total->minus($fee))->format(false),
                    'grand' => false,
                ],
            ])),
            'grand_total' => $total->format(false),
            'amount_in_words' => AmountInWords::for($total),
            'tax' => [],
            'refunds' => [],
            'notes' => [__('supplier.purchase_invoices.document.self_billed')],
            'thanks' => __('supplier.purchase_invoices.document.thanks'),
            'generated_at' => CarbonImmutable::now()->timezone((string) config('app.timezone'))->format('d M Y, h:i A'),
        ];
    }

    protected function date(CarbonImmutable $at): string
    {
        return $at->timezone((string) config('app.timezone'))->format('d M Y');
    }
}
