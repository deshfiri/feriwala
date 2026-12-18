<?php

namespace App\Console\Commands;

use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * `php artisan storefront-profit:charge-losses` — the storefront losses left
 * waiting for a person before every loss was made owed (owner, 2026-12-18),
 * worked out again under today's rule: each is charged to its Partner as a
 * payable, from the wallet as far as it carries and the rest owed.
 *
 * Without `--apply` it changes nothing: each is worked out inside a transaction
 * that is rolled back, so the report shows exactly what `--apply` would do. A
 * loss the rule still leaves with a person (a price raised after its 24 hours,
 * an earlier per-line credit) stays as it is. A repeat charges nothing twice:
 * a charged profit is no longer waiting.
 */
class StorefrontProfitChargeLossesCommand extends Command
{
    protected $signature = 'storefront-profit:charge-losses {--apply : Charge them}';

    protected $description = 'Charge the storefront losses waiting for review to their Partners, as every loss is now owed (dry run unless --apply)';

    public function handle(SettleStorefrontProfit $settle, DatabaseManager $database): int
    {
        $apply = (bool) $this->option('apply');

        $waiting = PartnerStorefrontProfit::query()
            ->where('status', StorefrontProfitStatus::ReviewRequired->value)
            ->where('status_reason', 'negative_profit')
            ->with(['order:id,reference', 'businessAccount:id,name'])
            ->orderBy('id')
            ->get();

        if ($waiting->isEmpty()) {
            $this->components->info('No storefront loss is waiting for review.');

            return self::SUCCESS;
        }

        $rows = [];
        $charged = 0;

        foreach ($waiting as $profit) {
            if (! $apply) {
                $database->beginTransaction();
            }

            try {
                $after = $settle->release($profit->id);
                $payable = PartnerPayable::query()->where('order_id', $profit->order_id)->first();
                $row = [
                    $profit->order->reference ?? '—',
                    $profit->businessAccount->name ?? '—',
                    $profit->profit_amount?->toDecimal() ?? '—',
                    $payable === null ? 'stays with a person ('.($after->status_reason ?? $after->status->value).')' : 'charged '.$payable->original_amount->toDecimal(),
                    $payable === null ? '—' : $payable->recovered_amount->toDecimal(),
                    $payable === null ? '—' : $payable->remaining()->toDecimal(),
                ];
                $charged += $payable === null ? 0 : 1;
            } finally {
                if (! $apply) {
                    $database->rollBack();
                }
            }

            $rows[] = $row;
        }

        $this->table(['Order', 'Partner', 'Profit', 'Outcome', 'From the wallet', 'Still owed'], $rows);

        $this->components->info($apply
            ? sprintf('Charged %d of %d loss(es). The rest stay with a person.', $charged, count($rows))
            : sprintf('%d of %d loss(es) would be charged. Nothing was changed: run with --apply to charge them.', $charged, count($rows)));

        return self::SUCCESS;
    }
}
