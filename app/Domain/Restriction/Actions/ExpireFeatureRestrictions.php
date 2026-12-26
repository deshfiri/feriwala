<?php

namespace App\Domain\Restriction\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\RestrictionEvents;
use App\Domain\Supplier\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Close the restrictions whose time has run out, record it and tell each
 * account once (D137).
 *
 * The feature came back the moment the restriction ended, whatever this
 * does: {@see FeatureRestrictions} reads the clock. This only writes down that
 * it happened. Each row is closed by a conditional update, so two sweeps
 * running together close and announce it once.
 */
class ExpireFeatureRestrictions
{
    public function __construct(
        protected RestrictionEvents $events,
        protected FeatureRestrictions $restrictions,
    ) {}

    /** Everything past its end, everywhere. How many were closed. */
    public function sweep(): int
    {
        $closed = 0;

        FeatureRestriction::query()
            ->whereNull('ended_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (FeatureRestriction $row) => $row->supplier_id !== null ? 's'.$row->supplier_id : 'a'.$row->business_account_id)
            ->each(function ($rows) use (&$closed) {
                $closed += $this->close(array_values($rows->all()));
            });

        return $closed;
    }

    /** Only one account's, before something reads or changes them. */
    public function forSubject(BusinessAccount|Supplier $subject): int
    {
        return $this->close(array_values(
            FeatureRestriction::query()->of($subject)
                ->whereNull('ended_at')
                ->whereNotNull('ends_at')
                ->where('ends_at', '<=', now())
                ->get()
                ->all(),
        ));
    }

    /**
     * @param  list<FeatureRestriction>  $rows  all of one account
     */
    protected function close(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $closed = DB::transaction(function () use ($rows) {
            $closed = [];

            foreach ($rows as $row) {
                $before = RestrictionEvents::state($row);

                $won = FeatureRestriction::query()
                    ->whereKey($row->id)
                    ->whereNull('ended_at')
                    ->where(fn (Builder $query) => $query->whereNotNull('ends_at')->where('ends_at', '<=', now()))
                    ->update([
                        'ended_at' => $row->ends_at,
                        'end_kind' => FeatureRestriction::ENDED_EXPIRED,
                        'updated_at' => now(),
                    ]);

                if ($won === 0) {
                    continue;
                }

                $row->refresh();
                $this->events->audit(RestrictionEvents::EXPIRED, $row, null, $before, null);
                $closed[] = $row;
            }

            $subject = $rows[0]->supplier_id !== null ? $rows[0]->supplier : $rows[0]->businessAccount;

            if ($subject !== null) {
                $this->events->notify($subject, RestrictionEvents::EXPIRED, $closed);
            }

            return $closed;
        });

        if ($closed !== []) {
            $this->restrictions->forget();
        }

        return count($closed);
    }
}
