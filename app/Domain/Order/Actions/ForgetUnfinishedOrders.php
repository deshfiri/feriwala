<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Models\UnfinishedOrder;

/** Deletes what was kept of a shopper 30 days after they were last there (D98). */
class ForgetUnfinishedOrders
{
    public function handle(): int
    {
        return UnfinishedOrder::query()->where('last_seen_at', '<', now()->subDays(UnfinishedOrder::KEPT_DAYS))->delete();
    }
}
