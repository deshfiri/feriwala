<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\StoreUpdate\Queries\EligibleStores;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Sending a version out (D49, D51): staff push it to the stores they choose and
 * release it once it has been tried; from then on every store that updates
 * automatically gets it, one by one, and a partner may take it for their own
 * store when they choose. Every decision is in the activity log.
 */
class ManageStoreRollout
{
    public function __construct(
        protected DatabaseManager $database,
        protected EligibleStores $stores,
        protected AdvanceStoreRollout $advance,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * Staff send a version to the stores they chose — a test store, a handful, or
     * every store that is behind. A store already at it, already updating, or
     * without the updater is counted and left out.
     *
     * @param  array<int, int>  $websiteIds
     * @return array{rollout: StoreRollout, queued: int, current: int, without_updater: int, busy: int}
     *
     * @throws StoreUpdateRefused
     */
    public function push(StoreRelease $release, array $websiteIds, User $actor): array
    {
        if ($websiteIds === []) {
            throw StoreUpdateRefused::because('choose_stores');
        }

        $planned = $this->database->transaction(function () use ($release, $websiteIds, $actor) {
            $this->lockedReady($release);

            $ids = $this->stores->query()->whereIn('id', $websiteIds)->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();

            if ($ids === []) {
                throw StoreUpdateRefused::because('store_not_connected');
            }

            $rollout = $this->open($release, StoreRollout::PUSH, $actor);
            $counts = $this->plan($rollout, $release, $ids);

            if ($counts['queued'] === 0 && $counts['without_updater'] === 0) {
                throw StoreUpdateRefused::because($counts['busy'] > 0 ? 'already_updating' : 'store_has_it');
            }

            return ['rollout' => $rollout, ...$counts];
        });

        $this->note($planned['rollout'], $actor, 'pushed', array_diff_key($planned, ['rollout' => true]));
        $this->advance->handle();

        return $planned;
    }

    /**
     * Every store may have it now: those that update automatically get it one
     * by one, and partners see it offered. Only after it has worked somewhere.
     *
     * @throws StoreUpdateRefused
     */
    public function release(StoreRelease $release, User $actor): int
    {
        $this->database->transaction(function () use ($release, $actor): void {
            $locked = $this->lockedReady($release);

            if ($locked->released_at !== null) {
                throw StoreUpdateRefused::because('already_released');
            }

            $released = StoreRelease::newestReleased();

            if ($released !== null && $released->version_order >= $locked->version_order) {
                throw StoreUpdateRefused::because('older_than_released');
            }

            if (! self::tried($locked)) {
                throw StoreUpdateRefused::because('test_first');
            }

            $locked->forceFill(['released_at' => CarbonImmutable::now(), 'released_by' => $actor->id])->save();
        });

        $this->audit->handle(new AuditEntry(
            action: 'store_update.released', actorId: $actor->id, auditableType: StoreRelease::class, auditableId: $release->id,
            after: ['version' => $release->version], module: PermissionModule::Website->value, isSensitive: true,
        ));

        $queued = $this->advance->offerReleased();
        $this->advance->handle();

        return $queued;
    }

    /** Whether a version has worked at a store at least once. */
    public static function tried(StoreRelease $release): bool
    {
        return StoreInstallation::query()->where('version', $release->version)->exists()
            || StoreUpdate::query()->where('wants', StoreUpdate::INSTALL)->where('status', StoreUpdateStatus::Updated)
                ->whereIn('store_rollout_id', StoreRollout::query()->where('store_release_id', $release->id)->select('id'))->exists();
    }

    /**
     * A partner takes the newest released version for their own store, now.
     * It never waits behind a release to every store.
     *
     * @throws StoreUpdateRefused
     */
    public function updateOwn(Website $website, User $actor): StoreRollout
    {
        $rollout = $this->database->transaction(function () use ($website, $actor) {
            $release = StoreRelease::newestReleased() ?? throw StoreUpdateRefused::because('nothing_released');

            if (! $this->stores->query()->whereKey($website->id)->exists()) {
                throw StoreUpdateRefused::because('store_not_connected');
            }

            $version = StoreInstallation::query()->where('website_id', $website->id)->value('version');

            if (! is_string($version)) {
                throw StoreUpdateRefused::because('store_without_updater');
            }

            if (! $release->isNewerThan($version)) {
                throw StoreUpdateRefused::because('store_has_it');
            }

            $rollout = $this->open($release, StoreRollout::PARTNER, $actor);

            if ($this->plan($rollout, $release, [$website->id])['queued'] === 0) {
                throw StoreUpdateRefused::because('already_updating');
            }

            return $rollout;
        });

        $this->note($rollout, $actor, 'partner_update', ['store' => $website->name]);
        $this->advance->handle();

        return $rollout;
    }

    /**
     * Whether new versions are installed on these stores once released. Turned
     * on, a store that is behind joins the release straight away.
     *
     * @param  array<int, int>  $websiteIds
     */
    public function setAutoUpdate(array $websiteIds, bool $enabled, User $actor): int
    {
        $changed = Website::query()->whereIn('id', $websiteIds)->where('store_auto_update', ! $enabled)->get(['id', 'name']);

        if ($changed->isEmpty()) {
            return 0;
        }

        Website::query()->whereIn('id', $changed->pluck('id'))->update(['store_auto_update' => $enabled]);

        foreach ($changed as $website) {
            $this->audit->handle(new AuditEntry(
                action: 'store_update.'.($enabled ? 'auto_on' : 'auto_off'), actorId: $actor->id, auditableType: Website::class,
                auditableId: $website->id, after: ['store' => $website->name], module: PermissionModule::Website->value,
            ));
        }

        if ($enabled) {
            $this->advance->offerReleased();
            $this->advance->handle();
        }

        return $changed->count();
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function pause(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Running, RolloutStatus::Testing], RolloutStatus::Paused, 'paused');
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function resume(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Paused, RolloutStatus::Stopped], RolloutStatus::Running, 'resumed');
        $this->advance->handle();
    }

    /**
     * No store that has not begun will begin. Those at work finish. Ending the
     * sending of a release takes the release back: nothing more updates by
     * itself, and partners are no longer offered it. Updated stores keep it.
     *
     * @throws StoreUpdateRefused
     */
    public function end(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Testing, RolloutStatus::Running, RolloutStatus::Paused, RolloutStatus::Stopped], RolloutStatus::Cancelled, 'ended', function (StoreRollout $locked): void {
            if ($locked->updates()->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->whereNotNull('heard_at')->exists()) {
                throw StoreUpdateRefused::because('stores_working');
            }

            $locked->updates()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked])
                ->update(['status' => StoreUpdateStatus::Skipped, 'reason' => 'ended', 'finished_at' => now()]);
            $this->takeBackRelease($locked);
        });
    }

    /**
     * Every store this sending updated goes back to what it had.
     *
     * @throws StoreUpdateRefused
     */
    public function goBack(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Testing, RolloutStatus::Running, RolloutStatus::Paused, RolloutStatus::Stopped, RolloutStatus::Done], RolloutStatus::GoingBack, 'going_back', function (StoreRollout $locked): void {
            if ($locked->updates()->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->whereNotNull('heard_at')->exists()) {
                throw StoreUpdateRefused::because('stores_working');
            }

            $locked->updates()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked])
                ->update(['status' => StoreUpdateStatus::Skipped, 'reason' => 'ended', 'finished_at' => now()]);

            // A store busy with another update is not taken back under it.
            $locked->updates()->where('status', StoreUpdateStatus::Updated)->whereNotNull('from_version')
                ->whereNotIn('website_id', $this->busyStores())
                ->update($this->rollbackRow());
            $this->takeBackRelease($locked);
        });
        $this->advance->handle();
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function goBackAt(StoreUpdate $update, User $actor): void
    {
        $this->onOne($update, function (StoreUpdate $locked): void {
            if ($locked->status !== StoreUpdateStatus::Updated || $locked->from_version === null) {
                throw StoreUpdateRefused::because('not_now');
            }

            $locked->forceFill($this->rollbackRow())->save();
        });
        $this->note($update->rollout, $actor, 'store_going_back', ['store' => $update->website->name]);
        $this->advance->handle();
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function tryAgain(StoreUpdate $update, User $actor): void
    {
        $this->onOne($update, function (StoreUpdate $locked): void {
            if (! $locked->status->canTryAgain() || $locked->wants !== StoreUpdate::INSTALL
                || $locked->rollout->release->status !== StoreRelease::READY) {
                throw StoreUpdateRefused::because('not_now');
            }

            $locked->forceFill([
                'status' => StoreUpdateStatus::Waiting, 'attempt' => $locked->attempt + 1, 'asks' => 0,
                'step' => null, 'reason' => null, 'detail' => null, 'asked_at' => null, 'heard_at' => null, 'finished_at' => null,
            ])->save();
        });
        $this->note($update->rollout, $actor, 'store_tried_again', ['store' => $update->website->name]);
        $this->advance->handle();
    }

    /**
     * Never offered to a store again.
     *
     * @throws StoreUpdateRefused
     */
    public function withdraw(StoreRelease $release, User $actor): void
    {
        if (StoreRollout::query()->where('store_release_id', $release->id)->whereIn('status', RolloutStatus::open())->exists()) {
            throw StoreUpdateRefused::because('end_first');
        }

        $release->forceFill(['status' => StoreRelease::WITHDRAWN])->save();
        $this->audit->handle(new AuditEntry(
            action: 'store_update.withdrawn', actorId: $actor->id, auditableType: StoreRelease::class, auditableId: $release->id,
            after: ['version' => $release->version], module: PermissionModule::Website->value, isSensitive: true,
        ));
    }

    /**
     * One row for each store that is to get the version. A store is in one open
     * update at most; the database holds that even against a race.
     *
     * @param  array<int, int>  $websiteIds
     * @return array{queued: int, current: int, without_updater: int, busy: int}
     */
    public function plan(StoreRollout $rollout, StoreRelease $release, array $websiteIds): array
    {
        $counts = ['queued' => 0, 'current' => 0, 'without_updater' => 0, 'busy' => 0];
        $versions = StoreInstallation::query()->whereIn('website_id', $websiteIds)->pluck('version', 'website_id');
        $busy = array_flip($this->busyStores($websiteIds));
        $now = CarbonImmutable::now();

        foreach ($websiteIds as $id) {
            $version = $versions[$id] ?? null;

            if (isset($busy[$id])) {
                $counts['busy']++;

                continue;
            }

            if (is_string($version) && ! $release->isNewerThan($version)) {
                $counts['current']++;

                continue;
            }

            if ($version === null) {
                // Never heard to have the updater: nobody to ask. Shown, so somebody updates it by hand.
                $rollout->updates()->create([
                    'website_id' => $id, 'group_number' => 1, 'status' => StoreUpdateStatus::Manual, 'reason' => 'no_updater', 'finished_at' => $now,
                ]);
                $counts['without_updater']++;

                continue;
            }

            $added = StoreUpdate::query()->insertOrIgnore([
                'store_rollout_id' => $rollout->id, 'website_id' => $id, 'group_number' => 1, 'wants' => StoreUpdate::INSTALL,
                'status' => StoreUpdateStatus::Waiting->value, 'from_version' => $version, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $counts[$added === 1 ? 'queued' : 'busy']++;
        }

        return $counts;
    }

    /**
     * Stores in an open update, of any sending.
     *
     * @param  array<int, int>|null  $among
     * @return array<int, int>
     */
    protected function busyStores(?array $among = null): array
    {
        return StoreUpdate::query()
            ->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked, StoreUpdateStatus::Working])
            ->when($among !== null, fn ($query) => $query->whereIn('website_id', $among))
            ->pluck('website_id')->map(fn ($id) => (int) $id)->all();
    }

    protected function open(StoreRelease $release, string $kind, User $actor): StoreRollout
    {
        return StoreRollout::query()->create([
            'store_release_id' => $release->id, 'kind' => $kind, 'status' => RolloutStatus::Running, 'current_group' => 1,
            'started_by' => $actor->id, 'sent_by' => $actor->id, 'sent_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @throws StoreUpdateRefused
     */
    protected function lockedReady(StoreRelease $release): StoreRelease
    {
        /** @var StoreRelease $locked */
        $locked = StoreRelease::query()->lockForUpdate()->findOrFail($release->id);

        if ($locked->status !== StoreRelease::READY) {
            throw StoreUpdateRefused::because('not_ready');
        }

        return $locked;
    }

    protected function takeBackRelease(StoreRollout $rollout): void
    {
        if ($rollout->kind === StoreRollout::RELEASE) {
            $rollout->release->forceFill(['released_at' => null, 'released_by' => null])->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rollbackRow(): array
    {
        return [
            'wants' => StoreUpdate::ROLLBACK, 'status' => StoreUpdateStatus::Waiting, 'asks' => 0, 'step' => null, 'reason' => null,
            'detail' => null, 'asked_at' => null, 'heard_at' => null, 'finished_at' => null,
        ];
    }

    /**
     * @param  list<RolloutStatus>  $from
     * @param  (callable(StoreRollout): void)|null  $also
     *
     * @throws StoreUpdateRefused
     */
    protected function move(StoreRollout $rollout, User $actor, array $from, RolloutStatus $to, string $what, ?callable $also = null): void
    {
        $this->database->transaction(function () use ($rollout, $from, $to, $also) {
            $locked = $this->locked($rollout);

            if (! in_array($locked->status, $from, true)) {
                throw StoreUpdateRefused::because('not_now');
            }

            if ($also !== null) {
                $also($locked);
            }

            $locked->forceFill([
                'status' => $to, 'stopped_because' => null, 'finished_at' => $to->isOpen() ? null : now(),
                // Carried on: only trouble from here on stops it again.
                ...($to === RolloutStatus::Running ? ['sent_at' => now()] : []),
            ])->save();
        });

        $this->note($rollout, $actor, $what);
    }

    /**
     * One store's update, again or back. A sending that had finished opens for it.
     *
     * @param  callable(StoreUpdate): void  $change
     *
     * @throws StoreUpdateRefused
     */
    protected function onOne(StoreUpdate $update, callable $change): void
    {
        try {
            $this->database->transaction(function () use ($update, $change): void {
                /** @var StoreUpdate $locked */
                $locked = StoreUpdate::query()->with('rollout.release')->lockForUpdate()->findOrFail($update->id);

                if (in_array($locked->rollout->status, [RolloutStatus::GoingBack, RolloutStatus::WentBack], true)) {
                    throw StoreUpdateRefused::because('closed');
                }

                $change($locked);

                if (! $locked->rollout->status->isOpen()) {
                    $locked->rollout->forceFill(['status' => RolloutStatus::Running, 'finished_at' => null, 'sent_at' => now()])->save();
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw StoreUpdateRefused::because('already_updating');
        }
    }

    protected function locked(StoreRollout $rollout): StoreRollout
    {
        /** @var StoreRollout $locked */
        $locked = StoreRollout::query()->with('release')->lockForUpdate()->findOrFail($rollout->id);

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    protected function note(StoreRollout $rollout, User $actor, string $what, array $facts = []): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'store_update.'.$what, actorId: $actor->id, auditableType: StoreRollout::class, auditableId: $rollout->id,
            after: ['version' => $rollout->release->version, 'kind' => $rollout->kind, ...$facts], module: PermissionModule::Website->value, isSensitive: true,
        ));
    }
}
