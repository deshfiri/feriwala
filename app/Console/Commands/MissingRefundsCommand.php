<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Actions\RequestCancelledOrderRefund;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Illuminate\Console\Command;

/**
 * `php artisan refunds:missing` — paid storefront orders cancelled before 2026-12-16,
 * whose customer was told they would be refunded while nothing was ever opened for it
 * (D75).
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the orders named
 * with `--order`: there is no "all". It opens a refund request for each and moves no
 * money: staff still decide it and give it back in Refunds. Running it again opens
 * nothing more.
 *
 * Business names are shown; no customer's details are.
 */
class MissingRefundsCommand extends Command
{
    protected $signature = 'refunds:missing
        {--order=* : Only these order references}
        {--apply : Open a refund request for the orders named with --order}';

    protected $description = 'List cancelled paid storefront orders with no refund opened; with --apply, open one for the orders named';

    public function handle(RequestCancelledOrderRefund $refunds, RefundableAmount $refundable): int
    {
        /** @var list<string> $references */
        $references = array_values(array_unique(array_filter(array_map(fn ($reference) => trim((string) $reference), (array) $this->option('order')))));
        $apply = (bool) $this->option('apply');

        if ($apply && $references === []) {
            $this->components->error('Name the orders with --order. Nothing was written.');

            return self::FAILURE;
        }

        $rows = [];
        $total = Money::zero();

        Order::query()
            ->where('source', OrderSource::Website->value)
            ->where('status', OrderStatus::RefundPending->value)
            ->whereNotNull('cancelled_at')
            ->when($references !== [], fn ($query) => $query->whereIn('reference', $references))
            ->with(['payment', 'businessAccount:id,name'])
            ->chunkById(200, function ($orders) use ($refunds, $refundable, $apply, &$rows, &$total): void {
                foreach ($orders as $order) {
                    $payment = $order->payment;

                    if ($payment === null || $payment->gateway === null || $payment->isPartnerOwned()
                        || (! $payment->status->isSettled() && $payment->status !== PaymentStatus::PartiallyRefunded)
                        || $refunds->opened($order) !== null) {
                        continue;
                    }

                    $amount = $refundable->handle($payment);

                    if (! $amount->isPositive()) {
                        continue;
                    }

                    $opened = $apply ? $refunds->handle($order, null, (string) ($order->cancellation_reason ?? 'Cancelled before its refund was opened.')) : null;
                    $total = $total->plus($amount);

                    $rows[] = [
                        $order->reference,
                        $order->businessAccount->name ?? '—',
                        $order->cancelled_at?->toDateString() ?? '—',
                        $payment->gateway,
                        $amount->toDecimal(),
                        match (true) {
                            $opened !== null => 'opened',
                            $apply => 'not opened',
                            default => 'missing',
                        },
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No cancelled paid order is missing its refund. Nothing was written.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Business', 'Cancelled', 'Paid with', 'To refund', 'Refund request'], $rows);
        $this->components->twoColumnDetail('Orders', count($rows).' ('.$total->toDecimal().')');
        $this->components->info($apply ? 'No money was moved: each waits in Refunds to be decided.' : 'Read-only: nothing was written.');

        return self::SUCCESS;
    }
}
