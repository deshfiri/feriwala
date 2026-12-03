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
use Illuminate\Database\DatabaseManager;

/**
 * Sending a version out, as a Super Admin decides it (D49). Every decision is in
 * the activity log.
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
     * @throws StoreUpdateRefused
     */
    public function test(StoreRelease $release, Website $website, User $actor): StoreRollout
    {
        $rollout = $this->database->transaction(function () use ($release, $website, $actor) {
            if ($release->status !== StoreRelease::READY) {
                throw StoreUpdateRefused::because('not_ready');
            }

            if (StoreRollout::query()->whereIn('status', RolloutStatus::open())->lockForUpdate()->exists()) {
                throw StoreUpdateRefused::because('another_open');
            }

            if (! $this->stores->query()->whereKey($website->id)->exists()) {
                throw StoreUpdateRefused::because('store_not_connected');
            }

            $version = StoreInstallation::query()->where('website_id', $website->id)->value('version');

            if (! is_string($version)) {
                throw StoreUpdateRefused::because('store_without_updater');
            }

            if (StoreRelease::orderOf($version) >= $release->version_order) {
                throw StoreUpdateRefused::because('store_has_it');
            }

            $rollout = StoreRollout::query()->create([
                'store_release_id' => $release->id, 'test_website_id' => $website->id,
                'status' => RolloutStatus::Testing, 'current_group' => 0, 'started_by' => $actor->id,
            ]);
            $rollout->updates()->create(['website_id' => $website->id, 'group_number' => 0, 'from_version' => $version, 'status' => StoreUpdateStatus::Waiting]);

            return $rollout;
        });

        $this->note($rollout, $actor, 'test_started', ['store' => $website->name]);
        $this->advance->handle($rollout);

        return $rollout;
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function sendToAll(StoreRollout $rollout, User $actor): StoreRollout
    {
        $rollout = $this->database->transaction(function () use ($rollout, $actor) {
            $locked = $this->locked($rollout);

            if ($locked->status !== RolloutStatus::Testing || $locked->release->status !== StoreRelease::READY) {
                throw StoreUpdateRefused::because('not_now');
            }

            if (! $locked->updates()->where('group_number', 0)->where('status', StoreUpdateStatus::Updated)->exists()) {
                throw StoreUpdateRefused::because('test_first');
            }

            $versions = StoreInstallation::query()->pluck('version', 'website_id');
            $already = $locked->updates()->pluck('website_id');
            $place = 0;

            foreach ($this->stores->query()->whereNotIn('id', $already)->orderBy('id')->pluck('id') as $id) {
                $version = $versions[$id] ?? null;

                if ($version !== null && StoreRelease::orderOf($version) >= $locked->release->version_order) {
                    continue;
                }

                // Never heard to have the updater: nobody to ask.
                $locked->updates()->create($version === null
                    ? ['website_id' => $id, 'group_number' => StoreRollout::LAST_GROUP, 'status' => StoreUpdateStatus::Manual, 'reason' => 'no_updater', 'finished_at' => now()]
                    : ['website_id' => $id, 'group_number' => $this->groupOf($place++), 'from_version' => $version, 'status' => StoreUpdateStatus::Waiting]);
            }

            $locked->forceFill(['status' => RolloutStatus::Running, 'current_group' => 1, 'sent_by' => $actor->id, 'sent_at' => now()])->save();

            return $locked;
        });

        $this->note($rollout, $actor, 'sent_to_all', ['stores' => $rollout->updates()->count()]);
        $this->advance->handle($rollout);

        return $rollout;
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function pause(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Running], RolloutStatus::Paused, 'paused');
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function resume(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Paused, RolloutStatus::Stopped], RolloutStatus::Running, 'resumed');
        $this->advance->handle($rollout->refresh());
    }

    /**
     * No store that has not begun will begin. Those at work finish.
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
        });
    }

    /**
     * Every store this version reached goes back to what it had.
     *
     * @throws StoreUpdateRefused
     */
    public function goBack(StoreRollout $rollout, User $actor): void
    {
        $this->move($rollout, $actor, [RolloutStatus::Testing, RolloutStatus::Running, RolloutStatus::Paused, RolloutStatus::Stopped, RolloutStatus::Done], RolloutStatus::GoingBack, 'going_back', function (StoreRollout $locked): void {
            if (! $locked->status->isOpen() && StoreRollout::query()->whereIn('status', RolloutStatus::open())->exists()) {
                throw StoreUpdateRefused::because('another_open');
            }

            if ($locked->updates()->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->whereNotNull('heard_at')->exists()) {
                throw StoreUpdateRefused::because('stores_working');
            }

            $locked->updates()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked])
                ->update(['status' => StoreUpdateStatus::Skipped, 'reason' => 'ended', 'finished_at' => now()]);
            $locked->updates()->where('status', StoreUpdateStatus::Updated)->whereNotNull('from_version')->update($this->rollbackRow());
        });
        $this->advance->handle($rollout->refresh());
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
        $this->advance->ask($update->refresh());
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function tryAgain(StoreUpdate $update, User $actor): void
    {
        $this->onOne($update, function (StoreUpdate $locked): void {
            if (! $locked->status->canTryAgain() || ! $locked->rollout->status->begins() || $locked->rollout->status === RolloutStatus::GoingBack) {
                throw StoreUpdateRefused::because('not_now');
            }

            $locked->forceFill([
                'wants' => StoreUpdate::INSTALL, 'status' => StoreUpdateStatus::Waiting, 'attempt' => $locked->attempt + 1, 'asks' => 0,
                'step' => null, 'reason' => null, 'detail' => null, 'asked_at' => null, 'heard_at' => null, 'finished_at' => null,
            ])->save();
        });
        $this->note($update->rollout, $actor, 'store_tried_again', ['store' => $update->website->name]);
        $this->advance->ask($update->refresh());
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
     * @return array<string, mixed>
     */
    protected function rollbackRow(): array
    {
        return [
            'wants' => StoreUpdate::ROLLBACK, 'status' => StoreUpdateStatus::Waiting, 'asks' => 0, 'step' => null, 'reason' => null,
            'detail' => null, 'asked_at' => null, 'heard_at' => null, 'finished_at' => null,
        ];
    }

    protected function groupOf(int $place): int
    {
        [$first, $second] = array_map('intval', (array) config('store_updates.groups'));

        return match (true) {
            $place < $first => 1,
            $place < $first + $second => 2,
            default => StoreRollout::LAST_GROUP,
        };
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
            ])->save();
        });

        $this->note($rollout, $actor, $what);
    }

    /**
     * @param  callable(StoreUpdate): void  $change
     *
     * @throws StoreUpdateRefused
     */
    protected function onOne(StoreUpdate $update, callable $change): void
    {
        $this->database->transaction(function () use ($update, $change): void {
            /** @var StoreUpdate $locked */
            $locked = StoreUpdate::query()->with('rollout')->lockForUpdate()->findOrFail($update->id);

            if (! $locked->rollout->status->isOpen()) {
                throw StoreUpdateRefused::because('closed');
            }

            $change($locked);
        });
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
            after: ['version' => $rollout->release->version, ...$facts], module: PermissionModule::Website->value, isSensitive: true,
        ));
    }
}
