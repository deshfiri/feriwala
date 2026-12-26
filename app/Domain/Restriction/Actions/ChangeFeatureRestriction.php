<?php

namespace App\Domain\Restriction\Actions;

use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\RestrictionEvents;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Give a restriction in force a new end: later (extended) or sooner (changed),
 * counted from now, or until removed (D137). Its start and feature stay; the
 * reason for the change goes into the audit log beside the one it was
 * applied with. The same end again changes nothing and tells nobody.
 */
class ChangeFeatureRestriction
{
    public function __construct(
        protected RestrictionEvents $events,
        protected FeatureRestrictions $restrictions,
    ) {}

    /**
     * @throws RestrictionRefused
     */
    public function handle(User $actor, FeatureRestriction $restriction, RestrictionRequest $request, string $reason): FeatureRestriction
    {
        $row = DB::transaction(function () use ($actor, $restriction, $request, $reason) {
            $row = FeatureRestriction::query()->whereKey($restriction->id)->lockForUpdate()->firstOrFail();

            if (! $row->isInForce()) {
                throw RestrictionRefused::noLongerInForce();
            }

            $now = now()->toImmutable();
            $endsAt = $request->endsAt($now, 'ends_at');
            $before = RestrictionEvents::state($row);
            $previous = $row->ends_at;

            $same = $previous === null
                ? $endsAt === null
                : $endsAt !== null && $previous->equalTo($endsAt);

            if ($same) {
                return $row;
            }

            $extended = $endsAt === null || ($previous !== null && $endsAt->greaterThan($previous));
            $event = $extended ? RestrictionEvents::EXTENDED : RestrictionEvents::CHANGED;

            $row->forceFill([
                'ends_at' => $endsAt,
                'changed_at' => $now,
                'changed_by' => $actor->id,
            ])->save();

            $this->events->audit($event, $row, $actor->id, $before, $reason);

            $subject = $row->supplier_id !== null ? $row->supplier : $row->businessAccount;

            if ($subject !== null) {
                $this->events->notify($subject, $event, [$row]);
            }

            return $row;
        });

        $this->restrictions->forget();

        return $row;
    }
}
