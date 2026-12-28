<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * The scheduled sweep over vendor orders nobody needs any more (D131, amended 2026-12-29):
 * the order ended, a change replaced its line, or the line went to another source, and the
 * vendor would still prepare goods it is not paid for.
 *
 * Whatever ends an order withdraws them itself ({@see GiveBackOrderStock}). This finds the
 * ones left from before it did, and any that a new way of ending an order forgets. It runs
 * ahead of {@see ExpireOverdueFulfilmentCommitments}, so a vendor is told that the goods are
 * not needed, not that it answered too late.
 *
 * Only what is still with the vendor. Goods Banij has are for staff to check, and paid for
 * by that, whatever became of the order.
 *
 * Idempotent and safe to re-run: each is read again under its own lock and its order's, so
 * one the vendor turned down, or an order that goes on after all, is left alone.
 */
class WithdrawLeftOverCommitments
{
    public const WHY = 'Left over: nobody needs these goods any more.';

    public function __construct(
        protected GiveBackOrderStock $stock,
        protected DatabaseManager $database,
        protected LogManager $log,
    ) {}

    /** @return int how many were withdrawn */
    public function handle(): int
    {
        $withdrawn = 0;

        SupplierFulfilmentCommitment::query()
            ->leftOver()
            ->orderBy('id')
            ->chunkById(100, function ($vendorOrders) use (&$withdrawn) {
                foreach ($vendorOrders as $vendorOrder) {
                    try {
                        $withdrawn += $this->withdraw($vendorOrder) ? 1 : 0;
                    } catch (Throwable $exception) {
                        $this->log->channel('supplier')->error('Could not withdraw a vendor order nobody needs', [
                            'commitment' => $vendorOrder->reference,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        return $withdrawn;
    }

    protected function withdraw(SupplierFulfilmentCommitment $vendorOrder): bool
    {
        return $this->database->transaction(function () use ($vendorOrder): bool {
            /** @var SupplierFulfilmentCommitment|null $locked */
            $locked = SupplierFulfilmentCommitment::query()->withVendor()->lockForUpdate()->find($vendorOrder->id);
            $item = $locked?->orderItem;

            if ($locked === null || $item === null) {
                return false;
            }

            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($item->order_id);
            $item->setRelation('order', $order);

            if ($locked->isNeeded()) {
                return false;
            }

            $this->stock->fromVendor($locked, $order, null, self::WHY);

            return true;
        });
    }
}
