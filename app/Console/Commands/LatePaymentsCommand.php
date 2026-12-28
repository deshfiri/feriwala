<?php

namespace App\Console\Commands;

use App\Domain\Billing\Actions\SettleLatePayments;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Support\Money\Money;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * `php artisan payments:late` — money that arrived after its checkout had closed and is not
 * yet where it belongs. Since D146 Banij puts such money there by itself, so what is listed
 * is mostly from before then:
 *
 *   - payments the gateway confirmed too late, still waiting for a person;
 *   - payments staff marked as paid for an order that was already cancelled: nothing gave
 *     that money back, and no button does.
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the payments named with
 * `--payment`: there is no "all", as staff may have dealt with one some other way. A
 * wholesale order's or change's money goes to the business's wallet, a shop order's opens a
 * refund for its customer, and a top-up is added to the wallet. A repeat finds nothing left.
 *
 * Business names are shown; no customer's details are.
 */
class LatePaymentsCommand extends Command
{
    protected $signature = 'payments:late
        {--payment=* : Only these payment references}
        {--apply : Put the money of the payments named with --payment where it belongs}';

    protected $description = 'List money that arrived too late and is not yet where it belongs; with --apply, put it there for the payments named';

    public function handle(SettleLatePayments $late, RefundableAmount $refundable): int
    {
        /** @var list<string> $references */
        $references = array_values(array_unique(array_filter(array_map(fn ($reference) => trim((string) $reference), (array) $this->option('payment')))));
        $apply = (bool) $this->option('apply');

        if ($apply && $references === []) {
            $this->components->error('Name the payments with --payment. Nothing was changed.');

            return self::FAILURE;
        }

        $rows = [];
        $total = Money::zero();
        $failed = 0;

        foreach ($this->payments($references) as $payment) {
            $order = $this->orderOf($payment);
            $left = $refundable->handle($payment);

            // Marked as paid for an order that was cancelled, and given back since.
            if (! $payment->needsReconciliation() && ! $left->isPositive()) {
                continue;
            }

            $can = $late->canPlace($payment) && $order?->status !== OrderStatus::OnHold;
            $outcome = $this->becomes($payment, $order);

            if ($apply && $can) {
                $done = $late->one($payment);
                $failed += $done ? 0 : 1;
                $outcome = $done ? 'done: '.$outcome : 'FAILED, and tried again every few minutes: see the payment log';
            }

            $total = $total->plus($left);
            $rows[] = [
                $payment->reference,
                $payment->businessAccount->name ?? '—',
                $payment->purpose->label(),
                $left->toDecimal(),
                (string) $payment->gateway,
                ($payment->reconciliation_required_at ?? $payment->completed_at)?->toDateTimeString() ?? '—',
                $order === null ? '—' : $order->reference.' ('.$order->status->label().')',
                $outcome,
            ];
        }

        if ($rows === []) {
            $this->components->info('No money that arrived too late is waiting. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(['Payment', 'Business', 'For', 'Amount', 'Gateway', 'Arrived', 'Order', $apply ? 'Outcome' : 'With --apply'], $rows);
        $this->components->twoColumnDetail('Payments', count($rows).' ('.$total->toDecimal().')');

        if (! $apply) {
            $this->components->info('Read-only: nothing was changed.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<string>  $references
     * @return iterable<int, Payment>
     */
    protected function payments(array $references): iterable
    {
        return Payment::query()
            ->with('businessAccount:id,name')
            ->when($references !== [], fn (Builder $query) => $query->whereIn('reference', $references))
            ->where(fn (Builder $query) => $query
                ->where('status', PaymentStatus::ReconciliationRequired->value)
                ->orWhere(fn (Builder $paid) => $paid
                    ->whereNotNull('gateway')
                    ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value])
                    ->whereIn('id', Order::query()->where('status', OrderStatus::Cancelled->value)->select('payment_id'))))
            ->lazyById(200);
    }

    protected function orderOf(Payment $payment): ?Order
    {
        return $payment->purpose === PaymentPurpose::WholesaleAdjustment
            ? WholesaleChangeRequest::query()->with('order')->where('payment_id', $payment->id)->first()?->order
            : Order::query()->where('payment_id', $payment->id)->first();
    }

    /** What putting it where it belongs would make of it. */
    protected function becomes(Payment $payment, ?Order $order): string
    {
        return match (true) {
            $payment->isPartnerOwned() => 'for the Partner: paid on their own gateway',
            $payment->purpose->paysForOrder() && $order?->status === OrderStatus::OnHold => 'for staff: its order is on hold',
            $payment->purpose === PaymentPurpose::WebsiteOrder => 'a refund opens for the customer',
            in_array($payment->purpose, [PaymentPurpose::WholesaleOrder, PaymentPurpose::WholesaleAdjustment], true) => 'back to the business\'s wallet',
            $payment->purpose->creditsWallet() => 'into the wallet it was for',
            default => 'for staff: "Mark as paid" goes ahead with it',
        };
    }
}
