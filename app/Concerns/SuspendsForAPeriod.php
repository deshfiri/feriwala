<?php

namespace App\Concerns;

use App\Domain\Account\Actions\EndSuspensionsThatRanOut;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A partner or vendor account suspended for a period (D149). `suspended_until`
 * is when it ends by itself; null is until staff lift it.
 *
 * It says something only while the account is suspended, so leaving that status
 * by any way clears it and no later suspension can inherit it. Closing keeps it:
 * reopening puts the account back exactly where it was (D148).
 *
 * @property CarbonImmutable|null $suspended_until
 */
trait SuspendsForAPeriod
{
    public static function bootSuspendsForAPeriod(): void
    {
        static::saving(function (Model $holder): void {
            $kept = [AccountStatus::Suspended, SupplierStatus::Suspended, AccountStatus::Closed, SupplierStatus::Closed];

            if ($holder->isDirty('status') && ! in_array($holder->getAttribute('status'), $kept, true)) {
                $holder->setAttribute('suspended_until', null);
            }
        });
    }

    public function initializeSuspendsForAPeriod(): void
    {
        $this->mergeCasts(['suspended_until' => 'immutable_datetime']);
    }

    public function isSuspended(): bool
    {
        return in_array($this->getAttribute('status'), [AccountStatus::Suspended, SupplierStatus::Suspended], true);
    }

    /** When this suspension ends by itself; null for none, or until it is lifted. */
    public function suspensionEndsAt(): ?CarbonImmutable
    {
        return $this->isSuspended() ? $this->suspended_until : null;
    }

    /**
     * Suspended for a period that is over: what {@see EndSuspensionsThatRanOut} lifts.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSuspensionRanOut(Builder $query): void
    {
        $query->where('status', AccountStatus::Suspended->value)
            ->whereNotNull('suspended_until')
            ->where('suspended_until', '<=', now());
    }

    public function suspensionHasRunOut(): bool
    {
        return $this->suspensionEndsAt()?->lessThanOrEqualTo(now()) ?? false;
    }
}
