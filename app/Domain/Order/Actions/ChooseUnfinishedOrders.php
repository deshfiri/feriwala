<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A shop's two choices (D98): whether unfinished orders are kept at all, and
 * whether one SMS goes by itself. Audited: the second is agreeing to pay for it.
 */
class ChooseUnfinishedOrders
{
    public function __construct(protected RecordAuditLog $audit) {}

    public function handle(Website $website, bool $keeps, bool $reminds, User $actor): void
    {
        DB::transaction(function () use ($website, $keeps, $reminds, $actor): void {
            /** @var Website $locked */
            $locked = Website::query()->lockForUpdate()->findOrFail($website->id);
            $before = ['keeps' => $locked->keeps_unfinished_orders, 'reminds' => $locked->reminds_unfinished_orders];
            // Nothing is kept, so there is nobody to remind.
            $after = ['keeps' => $keeps, 'reminds' => $keeps && $reminds];

            if ($before === $after) {
                return;
            }

            $locked->forceFill(['keeps_unfinished_orders' => $after['keeps'], 'reminds_unfinished_orders' => $after['reminds']])->save();

            $this->audit->handle(new AuditEntry(
                action: 'website.unfinished_orders_changed',
                actorId: $actor->id,
                auditableType: Website::class,
                auditableId: $locked->id,
                before: $before,
                after: $after,
                accountId: $locked->business_account_id,
                module: 'website',
            ));
        });
    }
}
