<?php

namespace App\Console\Commands;

use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\ReleaseSupplierPayableHold;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan vendor-payables:on-hold` — the vendors' payments on hold, and what becomes
 * of each. One whose order staff had let go on stayed on hold, so its vendor was never
 * paid, not even for goods Banij approved (found 2026-12-28; {@see ReleaseOrderHold} takes
 * it off hold since then). With `--apply` those come off hold as they would now
 * ({@see ReleaseSupplierPayableHold}): paid at once where Banij approved the goods, at the
 * Platform fee in force, and otherwise once it does. One whose order is still on hold waits
 * with it, and one whose order was cancelled, returned or not delivered is left to staff.
 *
 * Each order's are done in a transaction of their own: one that fails is left as it was,
 * and the others go on. A repeat finds nothing left to pay.
 *
 * Without `--apply` it only reads. It does not try them out and roll back: a purchase
 * invoice takes its number from a sequence, and a rollback does not give that back.
 */
class VendorPayablesOnHoldCommand extends Command
{
    protected $signature = 'vendor-payables:on-hold {--apply : Take those whose order went on off hold, and pay for the goods Banij approved}';

    protected $description = 'List the vendor payments on hold, and release those whose order went on (dry run unless --apply)';

    public function handle(ReleaseSupplierPayableHold $release, SupplierPayableBreakdowns $breakdowns): int
    {
        $apply = (bool) $this->option('apply');

        $orders = Order::query()
            ->whereIn('id', SupplierPayable::query()->where('status', PayableStatus::OnHold->value)->select('order_id'))
            ->orderBy('id')
            ->get();

        $rows = [];
        $released = 0;
        $paid = 0;
        $failed = 0;
        $total = Money::zero(Currency::base());

        foreach ($orders as $order) {
            $vendorOrders = SupplierFulfilmentCommitment::query()->ofOrder($order)->with('receipt')->orderBy('id')->get()
                ->keyBy(fn (SupplierFulfilmentCommitment $vendorOrder): int => $vendorOrder->findPayable()->id ?? 0);
            $payables = SupplierPayable::query()
                ->where('order_id', $order->id)
                ->where('status', PayableStatus::OnHold->value)
                ->with('supplier:id,business_name')
                ->orderBy('id')
                ->get();

            $left = match ($order->stage) {
                OrderStage::OnHold => 'waits for its order, which is on hold',
                OrderStage::Cancelled, OrderStage::DeliveryFailed, OrderStage::Returned => 'for staff: its order did not go through ('.$order->stage->label().')',
                default => null,
            };

            if ($left === null && $apply) {
                try {
                    if ($release->handle($order, null) === 0) {
                        // Someone else settled it since it was listed: not this run's to report.
                        continue;
                    }
                } catch (Throwable $throwable) {
                    $left = 'failed, and left as it was: '.$throwable->getMessage();
                    $failed += $payables->count();
                }
            }

            foreach ($payables as $payable) {
                $vendorOrder = $vendorOrders->get($payable->id);
                $row = [
                    $payable->reference,
                    $payable->supplier->business_name,
                    $order->reference,
                    $payable->held_at?->toDateString() ?? '—',
                    $payable->quantity.' x '.$payable->supplier_rate->toDecimal(),
                    match (true) {
                        $vendorOrder === null => '—',
                        $vendorOrder->receipt === null => $vendorOrder->status->label(),
                        default => sprintf('Banij approved %d of %d', $vendorOrder->receipt->approved_quantity, $vendorOrder->quantity),
                    },
                ];

                if ($left !== null) {
                    $rows[] = [...$row, $left];

                    continue;
                }

                [$status, $money] = $apply
                    ? $this->became($payable, $breakdowns)
                    : $this->wouldBecome($payable, $order, $vendorOrder, $release, $breakdowns);

                $released++;
                $rows[] = [...$row, match (true) {
                    $money !== null => 'paid '.$money->toDecimal(),
                    $status === PayableStatus::Eligible => 'off hold and earned: for staff to pay',
                    $payable->isPaidOnApproval() => 'off hold: paid when Banij approves the goods',
                    default => 'off hold: earned once its order is delivered and paid for',
                }];

                if ($money !== null) {
                    $paid++;
                    $total = $total->plus($money);
                }
            }
        }

        if ($rows === []) {
            $this->components->info('No vendor payment is on hold.');

            return self::SUCCESS;
        }

        $this->table(['Payment', 'Vendor', 'Order', 'On hold since', 'Goods', 'Vendor order', $apply ? 'Outcome' : 'With --apply'], $rows);

        $this->components->info($apply
            ? sprintf('%d of %d came off hold, %d of them paid, %s in all.', $released, count($rows), $paid, $total->toDecimal())
            : sprintf('%d of %d would come off hold, %d of them paid, %s in all. Nothing was changed: run with --apply to do it.', $released, count($rows), $paid, $total->toDecimal()));

        if ($failed > 0) {
            $this->components->error(sprintf('%d failed and stayed as before. Once that is put right, run this again.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * What it is now that it was released, and what its vendor was paid, if it was.
     *
     * @return array{PayableStatus, Money|null}
     */
    protected function became(SupplierPayable $payable, SupplierPayableBreakdowns $breakdowns): array
    {
        $after = SupplierPayable::query()->findOrFail($payable->id);

        return [$after->status, $after->status === PayableStatus::Settled ? $breakdowns->of($after)->net : null];
    }

    /**
     * What releasing it would make of it, and what its vendor would be paid, if it would be.
     *
     * @return array{PayableStatus, Money|null}
     */
    protected function wouldBecome(SupplierPayable $payable, Order $order, ?SupplierFulfilmentCommitment $vendorOrder, ReleaseSupplierPayableHold $release, SupplierPayableBreakdowns $breakdowns): array
    {
        if (! $payable->isPaidOnApproval()) {
            $earned = ($payable->delivered_at ?? $release->deliveredAt($order)) !== null
                && ($payable->payment_settled_at ?? $release->paidAt($order)) !== null;

            return [$earned ? PayableStatus::Eligible : PayableStatus::Pending, null];
        }

        $approved = min($vendorOrder->receipt->approved_quantity ?? 0, $payable->quantity - $payable->reversedQuantity());

        if ($approved <= 0) {
            return [PayableStatus::Pending, null];
        }

        $goods = $payable->supplier_rate->multipliedBy($approved);

        return [PayableStatus::Settled, $goods->minus($goods->percentage($breakdowns->of($payable)->feePercent ?? '0'))];
    }
}
