<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;

/**
 * Banij approved a vendor's goods, so the vendor is paid (D131, release 3).
 *
 * The vendor earns the agreed rate times the **approved** units, and the money
 * goes straight into its wallet as withdrawable money, in the same transaction
 * as the check that approved it. Units Banij did not approve are taken off the
 * payable as a `not_approved` reversal: the payable's figures are never edited.
 * Once paid, the vendor order is Completed.
 *
 * Only a payable on the goods-approval rule is paid this way. A payable made
 * before release 3 keeps its own rule (delivered and paid for, then settled by
 * staff), and a payable on hold waits for a person. Idempotent: the payable row
 * is locked, a second call finds it already earned, and the settlement carries
 * its own idempotency key.
 */
class PaySupplierForApprovedGoods
{
    public function __construct(
        protected SettleSupplierPayable $settle,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(SupplierFulfilmentCommitment $commitment, SupplierGoodsReceipt $receipt): ?SupplierPayable
    {
        if ($receipt->approved_quantity <= 0) {
            return null;
        }

        return $this->database->transaction(function () use ($commitment, $receipt) {
            $payable = $this->payableFor($commitment);

            if ($payable === null || ! $payable->isPaidOnApproval()) {
                return $payable;
            }

            /** @var SupplierPayable $locked */
            $locked = SupplierPayable::query()->lockForUpdate()->findOrFail($payable->id);

            if ($locked->status === PayableStatus::Pending && $locked->supplier_goods_receipt_id === null) {
                $this->earn($locked, $receipt);
            }

            if ($locked->status === PayableStatus::Eligible) {
                $this->settle->handle($locked, source: PayableChangeSource::System);
                $locked->refresh();
            }

            if ($locked->status === PayableStatus::Settled) {
                $this->complete($commitment);
            }

            return $locked;
        });
    }

    /** The approved units earn it; the rest are taken off, never earned. */
    protected function earn(SupplierPayable $payable, SupplierGoodsReceipt $receipt): void
    {
        $approved = min($receipt->approved_quantity, $payable->quantity - $payable->reversedQuantity());
        $notApproved = $payable->quantity - $payable->reversedQuantity() - $approved;

        if ($notApproved > 0) {
            SupplierPayableReversal::create([
                'supplier_payable_id' => $payable->id,
                'kind' => PayableReversalKind::NotApproved->value,
                'supplier_goods_receipt_id' => $receipt->id,
                'quantity' => $notApproved,
                'amount' => $payable->supplier_rate->multipliedBy($notApproved),
                'currency_code' => $payable->currency_code,
                'reason' => "Banij approved {$approved} of {$payable->quantity}.",
                'created_by' => $receipt->decided_by,
                'idempotency_key' => 'supplier-payable-not-approved:'.$payable->public_id,
                'created_at' => now(),
            ]);
        }

        $payable->forceFill([
            'supplier_goods_receipt_id' => $receipt->id,
            'eligible_at' => now(),
        ]);

        $payable->transitionWithHistory(
            PayableStatus::Eligible,
            StatusChange::bySystem(reason: "Banij approved {$approved} of {$payable->quantity}."),
            ['source' => PayableChangeSource::System],
        );

        $this->audit->handle(new AuditEntry(
            action: 'supplier_payable.eligible',
            actorId: $receipt->decided_by,
            auditableType: SupplierPayable::class,
            auditableId: $payable->id,
            after: [
                'approved' => $approved,
                'not_approved' => $notApproved,
                'amount' => $payable->netAmount()->toDecimal(),
                'receipt' => $receipt->id,
            ],
            accountId: $payable->supplier_id,
            module: PermissionModule::SupplierPayable->value,
        ));
    }

    protected function complete(SupplierFulfilmentCommitment $commitment): void
    {
        /** @var SupplierFulfilmentCommitment $locked */
        $locked = SupplierFulfilmentCommitment::query()->lockForUpdate()->findOrFail($commitment->id);

        if ($locked->status !== FulfilmentCommitmentStatus::Approved) {
            return;
        }

        $locked->forceFill(['completed_at' => now()]);

        $locked->transitionWithHistory(
            FulfilmentCommitmentStatus::Completed,
            StatusChange::bySystem(reason: 'The vendor was paid for the approved goods.'),
            ['source' => SupplierStatusChangeSource::System],
        );

        $commitment->setRawAttributes($locked->getAttributes(), sync: true);
    }

    protected function payableFor(SupplierFulfilmentCommitment $commitment): ?SupplierPayable
    {
        if ($commitment->isStockOrder()) {
            return SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $commitment->id)->first();
        }

        if ($commitment->order_item_allocation_id !== null) {
            return SupplierPayable::query()->where('order_item_allocation_id', $commitment->order_item_allocation_id)->first();
        }

        return SupplierPayable::query()
            ->where('order_item_id', $commitment->order_item_id)
            ->whereNull('order_item_allocation_id')
            ->latest('id')
            ->first();
    }
}
