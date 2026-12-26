<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Writes the purchase invoice for a vendor payable Banij has just paid (D131,
 * release 4), in the same transaction as the wallet credit.
 *
 * The invoice says what the credit paid for: the units still standing on the
 * payable (approved, less any taken off before it was paid) at the agreed
 * rate, which is exactly the amount credited. Idempotent on the payable: a
 * second call returns the invoice already written.
 */
class IssueSupplierPurchaseInvoice
{
    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    public function handle(SupplierPayable $payable, SupplierLedgerEntry $credit): SupplierPurchaseInvoice
    {
        $existing = SupplierPurchaseInvoice::query()->where('supplier_payable_id', $payable->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $units = $payable->quantity - $payable->reversedQuantity();
        $total = $payable->supplier_rate->multipliedBy($units);

        if ($units < 1 || ! $total->equals($credit->credit)) {
            throw new LogicException("Payable {$payable->reference} was paid {$credit->credit->toDecimal()}, not {$units} units at its rate.");
        }

        $supplied = $payable->suppliedItem();
        $issuedAt = CarbonImmutable::now();

        $invoice = SupplierPurchaseInvoice::create([
            'number' => SupplierPurchaseInvoice::nextNumber($issuedAt),
            'supplier_id' => $payable->supplier_id,
            'supplier_payable_id' => $payable->id,
            'supplier_goods_receipt_id' => $payable->supplier_goods_receipt_id,
            'supplier_fulfilment_commitment_id' => $payable->supplier_fulfilment_commitment_id,
            'order_id' => $payable->order_id,
            'product_name' => $supplied['product_name'],
            'variant_label' => $supplied['variant_label'],
            'quantity' => $units,
            'unit_rate' => $payable->supplier_rate,
            'total' => $total,
            'currency_code' => $payable->currency_code,
            'settlement_reference' => $credit->reference,
            'issued_at' => $issuedAt,
            'created_at' => $issuedAt,
        ]);

        $this->audit->handle(new AuditEntry(
            action: 'supplier_purchase_invoice.issued',
            auditableType: SupplierPurchaseInvoice::class,
            auditableId: $invoice->id,
            after: ['number' => $invoice->number, 'payable' => $payable->reference, 'total' => $total->toDecimal()],
            accountId: $payable->supplier_id,
            module: PermissionModule::SupplierPayable->value,
        ));

        return $invoice;
    }
}
