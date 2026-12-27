<?php

namespace App\Domain\Restriction\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Restriction\Queries\RestrictionOptions;
use App\Domain\Restriction\RestrictionEvents;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Restrict one or more features of a partner or vendor at once, each for its
 * own length, under one reason (D137).
 *
 * All or nothing: a feature already restricted, or one this account cannot
 * use, refuses the whole request, so a double-sent form changes nothing the
 * second time. The account row is locked meanwhile, so two members of staff
 * cannot open the same restriction twice; the partial unique index says so
 * again underneath.
 */
class ApplyFeatureRestrictions
{
    public function __construct(
        protected RestrictionOptions $options,
        protected ExpireFeatureRestrictions $expire,
        protected RestrictionEvents $events,
        protected FeatureRestrictions $restrictions,
    ) {}

    /**
     * @param  list<RestrictionRequest>  $requests
     * @return list<FeatureRestriction>
     *
     * @throws RestrictionRefused
     */
    public function handle(User $actor, BusinessAccount|Supplier|RestrictedCustomer $subject, array $requests, string $reason): array
    {
        // One that ran out but was not closed yet would hold the feature's
        // place: close it first, with its own notice.
        $this->expire->forSubject($subject);

        $rows = DB::transaction(function () use ($actor, $subject, $requests, $reason) {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first();

            if (! $this->options->mayRestrict($subject)) {
                throw RestrictionRefused::notRestrictable();
            }

            $offered = array_map(fn ($feature) => $feature->value, $this->options->offeredFor($subject));
            $open = FeatureRestriction::query()->of($subject)->whereNull('ended_at')->pluck('feature')
                ->map(fn ($feature) => $feature instanceof RestrictedFeature ? $feature->value : (string) $feature)->all();

            $now = now()->toImmutable();
            $rows = [];

            foreach ($requests as $index => $request) {
                if (! in_array($request->feature->value, $offered, true)) {
                    throw RestrictionRefused::notOffered($request->feature->label());
                }

                if (in_array($request->feature->value, $open, true)) {
                    throw RestrictionRefused::alreadyRestricted($request->feature->label());
                }

                $endsAt = $request->endsAt($now, "restrictions.{$index}.ends_at");

                $row = FeatureRestriction::query()->create([
                    'business_account_id' => $subject instanceof BusinessAccount ? $subject->id : null,
                    'supplier_id' => $subject instanceof Supplier ? $subject->id : null,
                    'restricted_customer_id' => $subject instanceof RestrictedCustomer ? $subject->id : null,
                    'feature' => $request->feature,
                    'reason' => $reason,
                    'starts_at' => $now,
                    'ends_at' => $endsAt,
                    'applied_by' => $actor->id,
                ]);

                $open[] = $request->feature->value;
                $this->events->audit(RestrictionEvents::APPLIED, $row, $actor->id, null, $reason);
                $rows[] = $row;
            }

            $this->events->notify($subject, RestrictionEvents::APPLIED, $rows);

            return $rows;
        });

        $this->restrictions->forget();

        return $rows;
    }
}
