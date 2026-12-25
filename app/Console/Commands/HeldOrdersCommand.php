<?php

namespace App\Console\Commands;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Actions\CancelHeldOrder;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan orders:held` — every order stuck on hold, and what cancelling it
 * would do (found 2026-12-16: staff could only let a held order go on, never
 * cancel it).
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the orders
 * named with `--order`: there is no "all". Each is cancelled on its own, in its
 * own transaction, through the same action the order page uses: one that is
 * refused or fails is left exactly as it was, is reported, and the rest go on.
 * Running it again for the same orders changes nothing.
 *
 * Business names are shown; no customer's details are.
 */
class HeldOrdersCommand extends Command
{
    protected $signature = 'orders:held
        {--order=* : Only these order references}
        {--apply : Cancel the orders named with --order}
        {--reason= : Why, recorded on each order (at least 10 characters)}
        {--as= : Email of the staff member doing it; left out, it is recorded as the system}';

    protected $description = 'List orders stuck on hold and what cancelling each would do; with --apply, cancel the ones named';

    public const MINIMUM_REASON = 10;

    public function handle(CancelHeldOrder $held, RecordAuditLog $audit): int
    {
        /** @var list<string> $references */
        $references = array_values(array_unique(array_filter(array_map(fn ($reference) => trim((string) $reference), (array) $this->option('order')))));

        return $this->option('apply') ? $this->apply($held, $audit, $references) : $this->report($held, $references);
    }

    /**
     * @param  list<string>  $references
     */
    protected function report(CancelHeldOrder $held, array $references): int
    {
        $rows = [];
        $ready = 0;

        CancelHeldOrder::stuck()
            ->when($references !== [], fn ($query) => $query->whereIn('reference', $references))
            ->with(['businessAccount:id,name', 'payment'])
            ->chunkById(200, function ($orders) use ($held, &$rows, &$ready) {
                foreach ($orders as $order) {
                    $check = $held->check($order);
                    $ready += $check->blocker === null ? 1 : 0;

                    $rows[] = [
                        $order->reference,
                        $this->kind($order),
                        $order->businessAccount->name ?? '—',
                        $order->stage === OrderStage::OnHold ? ($order->held_at?->toDateString() ?? 'not recorded') : 'parcel cancelled',
                        $order->payment?->status->value ?? 'none',
                        match (true) {
                            $check->refund === null => 'nothing paid',
                            $check->refundByStaff => $check->refund->toDecimal().' (staff decide)',
                            default => $check->refund->toDecimal().' to wallet',
                        },
                        $check->units,
                        $check->blocker ?? 'can be cancelled',
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No order is stuck on hold'.($references === [] ? '.' : ' with those references.').' Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Kind', 'Business', 'Held since', 'Payment', 'Refund', 'Units back', 'Cancelling it'], $rows);
        $this->components->info(sprintf('%d order(s) on hold, %d can be cancelled. Nothing was changed.', count($rows), $ready));

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $references
     */
    protected function apply(CancelHeldOrder $held, RecordAuditLog $audit, array $references): int
    {
        $reason = $this->option('reason');
        $reason = trim(is_string($reason) ? $reason : '');

        if ($references === []) {
            $this->components->error('Name each order to cancel with --order. Nothing was changed.');

            return self::FAILURE;
        }

        if (mb_strlen($reason) < self::MINIMUM_REASON) {
            $this->components->error('Give a --reason of at least '.self::MINIMUM_REASON.' characters. Nothing was changed.');

            return self::FAILURE;
        }

        $actor = null;

        $as = $this->option('as');
        $as = trim(is_string($as) ? $as : '');

        if ($as !== '') {
            $actor = User::query()->where('email', $as)->first();

            if ($actor === null) {
                $this->components->error('No staff member has that email. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $done = [];
        $left = [];

        foreach ($references as $reference) {
            $order = Order::query()->where('reference', $reference)->first();

            try {
                [$result, $note] = match (true) {
                    ! $order instanceof Order => [false, 'no order has that reference'],
                    ! CancelHeldOrder::stuck()->whereKey($order->id)->exists() => [false, 'not on hold (now '.$order->stage->value.')'],
                    $actor !== null && ! Gate::forUser($actor)->allows('transition', $order) => [false, 'that staff member may not change orders'],
                    default => [$held->handle($order, $actor, $reason), 'cancelled'],
                };
            } catch (OrderRefused|StoreOrderRefused $refused) {
                [$result, $note] = [false, $refused->getMessage()];
            } catch (Throwable $failure) {
                // Its transaction rolled back: the order is as it was.
                report($failure);
                [$result, $note] = [false, 'failed and was left as it was: '.$failure::class];
            }

            $result ? $done[] = $reference : $left[$reference] = $note;
            $this->line(sprintf('%s  %s  %s', $result ? 'CANCELLED' : 'LEFT     ', $reference, $result ? '' : $note));
        }

        $audit->handle(new AuditEntry(
            action: 'order.held_repair_run',
            actorId: $actor?->id,
            after: ['cancelled' => $done, 'left' => $left],
            reason: $reason,
            module: 'order',
            isSensitive: true,
        ));
        Log::info('Held orders repair run', ['cancelled' => $done, 'left' => $left]);

        $this->components->info(sprintf('%d cancelled, %d left as they were.', count($done), count($left)));

        return $left === [] ? self::SUCCESS : self::FAILURE;
    }

    protected function kind(Order $order): string
    {
        return match ($order->source) {
            OrderSource::ErpWholesale => 'wholesale',
            OrderSource::Website => 'storefront',
            default => $order->source->value,
        };
    }
}
