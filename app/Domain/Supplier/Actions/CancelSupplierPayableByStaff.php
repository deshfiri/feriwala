<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Staff cancelling a vendor payable that was never earned, from its own page
 * (D131, release 3).
 *
 * A payable still waiting (pending or on hold) is cancelled together with the
 * vendor order behind it, so the two never disagree: a live vendor order is
 * released the way a staff cancel on the order page releases it (held stock
 * back to the vendor, the line back to staff for another source), which
 * cancels the payable too. Once the goods have left the vendor, the payable is
 * settled by Banij's check instead, so it cannot be cancelled here; a paid
 * payable is corrected by claiming units back. Needs `supplier_payable.approve`
 * and a reason.
 */
class CancelSupplierPayableByStaff
{
    public function __construct(
        protected ReleaseSupplierCommitment $release,
        protected CancelSupplierPayable $cancel,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function handle(SupplierPayable $payable, User $actor, string $reason): SupplierPayable
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve))) {
            throw new AuthorizationException('Cancelling a vendor payable needs supplier_payable.approve.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('supplier.admin.payables.cancel.reason_required'));
        }

        return $this->database->transaction(function () use ($payable, $actor, $reason) {
            /** @var SupplierPayable $locked */
            $locked = SupplierPayable::query()->lockForUpdate()->findOrFail($payable->id);

            if (! in_array($locked->status, [PayableStatus::Pending, PayableStatus::OnHold], true)) {
                throw new InvalidArgumentException(__('supplier.admin.payables.cancel.not_open'));
            }

            $commitment = $this->vendorOrderOf($locked);

            if ($commitment !== null && $commitment->status->isHandedOver()) {
                throw new InvalidArgumentException(__('supplier.admin.payables.cancel.goods_with_banij'));
            }

            if ($commitment !== null && ! $commitment->status->isTerminal()) {
                $this->release->handle($commitment, $reason, $actor, SupplierStatusChangeSource::Staff);
            }

            // Released already cancelled it; one with no live vendor order is cancelled here.
            $this->cancel->cancelOne($locked, $reason, $actor->id);

            return $locked->refresh();
        });
    }

    protected function vendorOrderOf(SupplierPayable $payable): ?SupplierFulfilmentCommitment
    {
        $query = SupplierFulfilmentCommitment::query()->lockForUpdate();

        if ($payable->supplier_fulfilment_commitment_id !== null) {
            return $query->find($payable->supplier_fulfilment_commitment_id);
        }

        if ($payable->order_item_allocation_id !== null) {
            return $query->where('order_item_allocation_id', $payable->order_item_allocation_id)->first();
        }

        return $query->where('order_item_id', $payable->order_item_id)
            ->whereNull('order_item_allocation_id')
            ->whereNotIn('status', [FulfilmentCommitmentStatus::Failed->value, FulfilmentCommitmentStatus::Cancelled->value])
            ->latest('id')
            ->first();
    }
}
