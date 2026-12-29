<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Account\Actions\ChangeSuspensionEnd;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\SweepKycDeadlines;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Notifications\Supplier\SupplierKycDeadlineApproaching;
use App\Notifications\Supplier\SupplierKycDeadlineMissed;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;

/**
 * A Vendor's "verify again" deadline, kept exactly as a Partner's is (§7.4;
 * {@see SweepKycDeadlines}; D114): a reminder the set
 * number of days before, and, once it passes with the verification still
 * owed, what staff chose (suspended after the deadline), or, when they chose
 * nothing and Settings restricts active accounts, the Vendor is suspended
 * until it is approved.
 *
 * Each happens once, however often this runs. Does nothing while deadlines
 * are switched off.
 */
class SweepSupplierKycDeadlines
{
    /** The Vendor still owes these. */
    private const OWED = [
        SupplierKycStatus::Draft,
        SupplierKycStatus::CorrectionRequired,
        SupplierKycStatus::Rejected,
    ];

    public function __construct(
        protected KycDeadlines $deadlines,
        protected ChangeSuspensionEnd $changeSuspensionEnd,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return array{warned: int, enforced: int}
     */
    public function handle(): array
    {
        if (! $this->deadlines->isEnabled()) {
            return ['warned' => 0, 'enforced' => 0];
        }

        return ['warned' => $this->warn(), 'enforced' => $this->enforce()];
    }

    private function warn(): int
    {
        $days = $this->deadlines->warningDays();

        if ($days === null) {
            return 0;
        }

        $warned = 0;

        $this->owed()
            ->whereNull('deadline_warned_at')
            ->where('deadline_at', '>', $this->now())
            ->where('deadline_at', '<=', $this->now()->addDays($days))
            ->with('supplier')
            ->chunkById(200, function ($rounds) use (&$warned) {
                foreach ($rounds as $round) {
                    // Claimed by the update: a second run finds it taken.
                    $claimed = SupplierKycSubmission::query()
                        ->whereKey($round->id)
                        ->whereNull('deadline_warned_at')
                        ->update(['deadline_warned_at' => now()]);

                    if ($claimed === 0 || $round->deadline_at === null) {
                        continue;
                    }

                    $supplier = $round->supplier;
                    $left = max(1, (int) ceil($this->now()->diffInDays($round->deadline_at, absolute: true)));

                    $supplier->notify((new SupplierKycDeadlineApproaching(
                        __('supplier.reverification.days_left', ['days' => $left], $supplier->locale ?? config('app.locale')),
                    ))->locale($supplier->locale));
                    $warned++;
                }
            });

        return $warned;
    }

    private function enforce(): int
    {
        $enforced = 0;

        $this->owed()
            ->whereNull('deadline_enforced_at')
            ->where('deadline_at', '<=', $this->now())
            ->chunkById(200, function ($rounds) use (&$enforced) {
                foreach ($rounds as $round) {
                    $enforced += $this->enforceOne($round) ? 1 : 0;
                }
            });

        return $enforced;
    }

    private function enforceOne(SupplierKycSubmission $round): bool
    {
        $keepsSuspended = false;

        $supplier = $this->database->transaction(function () use ($round, &$keepsSuspended) {
            $locked = SupplierKycSubmission::query()->lockForUpdate()->find($round->id);

            if ($locked === null || $locked->deadline_enforced_at !== null || ! $locked->isOverdue()) {
                return null;
            }

            $locked->forceFill(['deadline_enforced_at' => now()])->save();

            /** @var Supplier $supplier */
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($locked->supplier_id);

            // What staff chose; else, when they chose nothing, the platform's
            // rule for active accounts, as for a Partner.
            $suspends = $locked->imposes(KycConsequence::SuspendAfterDeadline);
            $byPlatform = ! $suspends && $locked->consequences() === [] && $this->deadlines->restrictsActiveAccounts();

            if ($supplier->status === SupplierStatus::Approved && ($suspends || $byPlatform)) {
                $supplier->transitionWithHistory(
                    SupplierStatus::Suspended,
                    new StatusChange(reason: 'KYC deadline passed.', publicNote: __('supplier.reverification.suspended_note', [], $supplier->locale ?? config('app.locale'))),
                    ['source' => SupplierStatusChangeSource::System],
                );

                // Lifted when it is approved, as a Partner's restriction is.
                $locked->forceFill(['suspended_for_deadline' => $byPlatform])->save();

                $this->audit->handle(new AuditEntry(
                    action: 'supplier.suspended',
                    actorType: 'system',
                    actorLabel: 'KYC deadline',
                    auditableType: Supplier::class,
                    auditableId: $supplier->id,
                    before: ['status' => SupplierStatus::Approved->value],
                    after: ['status' => SupplierStatus::Suspended->value],
                    reason: 'KYC deadline passed.',
                    module: PermissionModule::Supplier->value,
                ));
            }

            $keepsSuspended = $supplier->suspensionEndsAt() !== null && ($suspends || $byPlatform);

            return $supplier;
        });

        if ($supplier === null) {
            return false;
        }

        // Suspended for a period already (D149): it no longer ends by itself.
        if ($keepsSuspended) {
            $this->changeSuspensionEnd->handle($supplier, null, null, 'KYC deadline passed.');
        }

        $supplier->notify((new SupplierKycDeadlineMissed)->locale($supplier->locale));

        return true;
    }

    /**
     * @return Builder<SupplierKycSubmission>
     */
    private function owed(): Builder
    {
        return SupplierKycSubmission::query()
            ->where('purpose', KycRoundPurpose::Reverification->value)
            ->whereNotNull('deadline_at')
            ->whereIn('status', array_map(fn (SupplierKycStatus $status) => $status->value, self::OWED));
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'));
    }
}
