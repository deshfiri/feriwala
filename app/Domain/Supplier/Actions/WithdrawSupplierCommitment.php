<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Models\User;
use App\Notifications\Supplier\SupplierOrderWithdrawn;
use Illuminate\Database\DatabaseManager;

/**
 * An order line is not going ahead -- its order was cancelled or never paid, a change
 * replaced it, or staff gave it to another source -- so what a vendor was to supply for it
 * is not wanted any more (D131, amended 2026-12-29: the vendor was left preparing goods
 * nobody would pay for, or was not paid for goods Banij had).
 *
 * A vendor order and its payment end together, and where the goods are decides how:
 *
 *   - **with the vendor**: withdrawn. Its payment is cancelled with it, and the vendor told.
 *     It reads that Banij no longer needs the goods: never who ended the order, nor why.
 *   - **with Banij**, or on their way there: it stands. Banij's check of the goods decides,
 *     and pays for the units it approves, whatever became of the order. A payment held with
 *     the order is held no more. What Banij approved is its own, and goes into its stock
 *     ({@see KeepApprovedGoods}), now or once they are checked. Not goods a parcel already
 *     brought back into it.
 *
 * A payment on the rule before D131 is earned by delivery alone, so it ends with the line.
 *
 * What the vendor held for the line is the caller's to give back ({@see GiveBackOrderStock}).
 * Within its transaction, the vendor orders locked before their order
 * ({@see SupplierFulfilmentCommitment::lockOfOrder()}). Asked twice, it changes nothing more.
 */
class WithdrawSupplierCommitment
{
    /** What the vendor reads on its order, and beside its payment ({@see inWords()}). */
    public const REASON = 'Banij no longer needs these goods.';

    public function __construct(
        protected AdvanceSupplierFulfilmentCommitment $advance,
        protected CancelSupplierPayable $cancelPayable,
        protected ReleaseSupplierPayableHold $payableHold,
        protected KeepApprovedGoods $keep,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  User|null  $actor  who ended the line, if a person did
     * @param  string  $why  for staff's records only
     * @param  bool  $goodsAway  what Banij bought left with the order's parcel, or is still set aside
     *                           for it: it does not go into stock here
     * @return bool whether the vendor order stands, its goods being with Banij
     */
    public function handle(SupplierFulfilmentCommitment $vendorOrder, ?User $actor, string $why, bool $goodsAway = false): bool
    {
        return $this->database->transaction(function () use ($vendorOrder, $actor, $why, $goodsAway): bool {
            /** @var SupplierFulfilmentCommitment $locked */
            $locked = SupplierFulfilmentCommitment::query()->with(['offer.supplier', 'receipt'])->lockForUpdate()->findOrFail($vendorOrder->id);

            $payable = $locked->findPayable();
            $withBanij = $locked->status->isHandedOver() && $locked->status !== FulfilmentCommitmentStatus::Rejected;

            if ($withBanij && $payable?->isPaidOnApproval() === true) {
                $this->payableHold->forGoodsWithBanij($locked, $payable, $actor);

                if ($locked->receipt !== null && ! $goodsAway && ! BoughtVendorGoods::cameBack($locked)) {
                    $this->keep->handle($locked, $locked->receipt->approved_quantity, $actor);
                }

                return true;
            }

            if ($locked->isWithVendor()) {
                $this->withdraw($locked, $actor, $why);
            }

            if ($payable !== null) {
                $this->cancelPayable->cancelOne($payable, self::REASON, $actor?->id, PayableChangeSource::System);
            }

            return $withBanij;
        });
    }

    protected function withdraw(SupplierFulfilmentCommitment $vendorOrder, ?User $actor, string $why): void
    {
        $before = $vendorOrder->status;

        $this->advance->cancel($vendorOrder, $actor, self::REASON, SupplierStatusChangeSource::System);

        $this->audit->handle(new AuditEntry(
            action: 'supplier_commitment.withdrawn',
            actorId: $actor?->id,
            actorType: $actor === null ? 'system' : 'user',
            auditableType: SupplierFulfilmentCommitment::class,
            auditableId: $vendorOrder->id,
            before: ['status' => $before->value],
            after: ['status' => $vendorOrder->status->value, 'reference' => $vendorOrder->reference],
            reason: $why,
            accountId: $vendorOrder->offer->supplier_id,
            module: PermissionModule::Order->value,
        ));

        self::tell($vendorOrder);
    }

    /** Why a vendor order was cancelled, in the reader's language where the reason is this one's own. */
    public static function inWords(?string $reason): ?string
    {
        if ($reason !== self::REASON) {
            return $reason;
        }

        return __('supplier.fulfilment.not_needed');
    }

    /** The vendor hears of it once it stands, in the panel and by email. */
    public static function tell(SupplierFulfilmentCommitment $vendorOrder): void
    {
        $supplier = $vendorOrder->offer->supplier;

        $vendorOrder->getConnection()->afterCommit(
            fn () => $supplier->notify((new SupplierOrderWithdrawn($vendorOrder))->locale($supplier->locale)),
        );
    }
}
