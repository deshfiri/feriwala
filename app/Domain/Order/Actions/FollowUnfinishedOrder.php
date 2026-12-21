<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Exceptions\UnfinishedOrderRefused;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** The shop says how it went with an unfinished order: in touch, or not wanted (D98). */
class FollowUnfinishedOrder
{
    public function __construct(protected RecordAuditLog $audit) {}

    /** @throws UnfinishedOrderRefused */
    public function handle(UnfinishedOrder $unfinished, UnfinishedOrderStatus $to, User $actor): UnfinishedOrder
    {
        return DB::transaction(function () use ($unfinished, $to, $actor): UnfinishedOrder {
            /** @var UnfinishedOrder $kept */
            $kept = UnfinishedOrder::query()->lockForUpdate()->findOrFail($unfinished->id);
            $from = $kept->status;

            if ($from === $to) {
                return $kept;
            }

            // Only an order makes it ordered.
            if ($to === UnfinishedOrderStatus::Ordered || ! $kept->canTransitionTo($to)) {
                throw UnfinishedOrderRefused::because('closed');
            }

            $kept->transitionTo($to)->save();

            $this->audit->handle(new AuditEntry(
                action: 'order.unfinished_followed',
                actorId: $actor->id,
                auditableType: UnfinishedOrder::class,
                auditableId: $kept->id,
                before: ['status' => $from->value],
                after: ['status' => $to->value],
                accountId: $kept->business_account_id,
                module: 'order',
            ));

            return $kept;
        });
    }
}
