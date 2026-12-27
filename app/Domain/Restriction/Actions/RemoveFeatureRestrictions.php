<?php

namespace App\Domain\Restriction\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Restriction\RestrictionEvents;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * End one or more restrictions of an account now (D137). The others stay as
 * they are. The rows are closed, never deleted, so they remain its history.
 *
 * Only this account's own restrictions are read, so a list naming another
 * account's restriction ends nothing of theirs. One already ended is passed
 * over: sending the same removal twice ends nothing twice and tells the
 * account once.
 */
class RemoveFeatureRestrictions
{
    public function __construct(
        protected RestrictionEvents $events,
        protected FeatureRestrictions $restrictions,
    ) {}

    /**
     * @param  list<string>  $publicIds
     * @return list<FeatureRestriction>
     *
     * @throws RestrictionRefused when none of them is in force
     */
    public function handle(User $actor, BusinessAccount|Supplier|RestrictedCustomer $subject, array $publicIds, string $reason): array
    {
        $ended = DB::transaction(function () use ($actor, $subject, $publicIds, $reason) {
            $rows = FeatureRestriction::query()
                ->of($subject)
                ->whereIn('public_id', $publicIds)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->get();

            $now = now()->toImmutable();
            $ended = [];

            foreach ($rows as $row) {
                if (! $row->isInForce()) {
                    continue;
                }

                $before = RestrictionEvents::state($row);

                $row->forceFill([
                    'ended_at' => $now,
                    'end_kind' => FeatureRestriction::ENDED_REMOVED,
                    'ended_by' => $actor->id,
                    'end_reason' => $reason,
                ])->save();

                $this->events->audit(RestrictionEvents::REMOVED, $row, $actor->id, $before, $reason);
                $ended[] = $row;
            }

            if ($ended === [] && $publicIds !== []) {
                throw RestrictionRefused::noLongerInForce();
            }

            $this->events->notify($subject, RestrictionEvents::REMOVED, $ended);

            return $ended;
        });

        $this->restrictions->forget();

        return $ended;
    }
}
