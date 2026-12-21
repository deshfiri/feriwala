<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Jobs\AskStoreToUpdate;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;

/**
 * What a store says about itself, and what it is told (D49).
 */
class HearFromStore
{
    /** One thing a store's hosting lacks: a word, and for a folder, where. */
    public const NEED = '/^[a-z_]{1,30}(:[A-Za-z0-9_\/.-]{1,60})?$/';

    public function __construct(protected AdvanceStoreRollout $advance) {}

    /** The version a store runs. Written when it changes, else at most hourly. */
    /**
     * What the store's hosting lacks for it to update itself, as it says each
     * time it asks for updates: `sodium`, `zip`, `dom`, `not_writable:/public`,
     * or `none`. A store too old to say sends nothing, and what is known stays as it was.
     */
    public function needs(Website $website, ?string $needs): void
    {
        if ($needs === null) {
            return;
        }

        $list = array_slice(array_filter(
            array_map('trim', explode(',', $needs)),
            fn (string $need) => $need !== 'none' && preg_match(self::NEED, $need) === 1,
        ), 0, 10);

        StoreInstallation::query()->where('website_id', $website->id)->update(['needs' => json_encode($list)]);
    }

    public function runs(Website $website, string $version, ?string $php = null): void
    {
        if (! StoreRelease::isVersion($version)) {
            return;
        }

        /** @var StoreInstallation|null $known */
        $known = StoreInstallation::query()->where('website_id', $website->id)->first();

        if ($known !== null && $known->version === $version && ($php === null || $known->php === $php) && $known->seen_at->isAfter(now()->subHour())) {
            return;
        }

        StoreInstallation::query()->updateOrCreate(
            ['website_id' => $website->id],
            ['version' => $version, 'seen_at' => now(), ...($php === null ? [] : ['php' => mb_substr($php, 0, 20)])],
        );
    }

    /** What this store is meant to do now, if anything. */
    public function current(Website $website): ?StoreUpdate
    {
        /** @var StoreUpdate|null $update */
        $update = StoreUpdate::query()
            ->with('rollout.release')
            ->where('website_id', $website->id)
            ->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])
            ->latest('id')
            ->first();

        if ($update === null || ! $update->rollout->status->isOpen()) {
            return null;
        }

        // A version taken back is not handed out, to anybody who has not begun.
        if ($update->wants === StoreUpdate::INSTALL && $update->rollout->release->status !== StoreRelease::READY) {
            return null;
        }

        return $update;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function instruction(Website $website, string $version): ?array
    {
        $update = $this->current($website);

        if ($update === null) {
            return null;
        }

        if ($update->from_version === null && StoreRelease::isVersion($version)) {
            $update->from_version = $version;
        }

        $update->forceFill(['heard_at' => CarbonImmutable::now()])->save();

        if ($update->wants === StoreUpdate::ROLLBACK) {
            return ['action' => 'rollback', 'version' => $update->from_version];
        }

        $release = $update->rollout->release;

        // It runs this version or a newer one already: nothing to do, and that is
        // the answer — rather than asking it again until it counts as silent.
        if ($update->status === StoreUpdateStatus::Asked && StoreRelease::isVersion($version) && ! $release->isNewerThan($version)) {
            $this->runs($website, $version);
            $update->finish(StoreUpdateStatus::Updated, 'already_there');
            $this->advance->handle();

            return null;
        }

        /** @var StoreRelease|null $installed */
        $installed = StoreRelease::isVersion($version)
            ? StoreRelease::query()->where('version', $version)->where('status', '!=', StoreRelease::RECEIVING)->first()
            : null;

        return [
            'action' => 'install',
            'version' => $release->version,
            'attempt' => $update->id.'-'.$update->attempt,
            'manifest' => base64_encode($release->manifest),
            'signature' => $release->signature,
            'baseline' => $installed === null ? null : ['manifest' => base64_encode($installed->manifest), 'signature' => $installed->signature],
        ];
    }

    /**
     * @param  array{version: string, php?: string|null, target?: string|null, attempt?: string|null, state: string, step?: string|null, reason?: string|null, detail?: string|null}  $report
     */
    public function report(Website $website, array $report): void
    {
        $this->runs($website, $report['version'], $report['php'] ?? null);

        $update = $this->current($website);
        $status = StoreUpdateStatus::tryFrom($report['state']);

        if ($update === null || $status === null) {
            return;
        }

        $update->forceFill(['heard_at' => CarbonImmutable::now()])->save();
        $reason = $report['reason'] ?? null;
        $detail = $report['detail'] ?? null;

        if ($update->wants === StoreUpdate::ROLLBACK) {
            if ($status === StoreUpdateStatus::Working) {
                $update->forceFill(['status' => $status, 'step' => $report['step'] ?? null])->save();
                $this->callBack($update, [5, 12]);
            }

            if (in_array($status, [StoreUpdateStatus::RolledBack, StoreUpdateStatus::Manual, StoreUpdateStatus::Failed], true)
                && ($status !== StoreUpdateStatus::RolledBack || $report['version'] === $update->from_version)) {
                $update->finish($status, $reason, $detail);
                $this->advance->handle();
            }

            return;
        }

        // About another version, or an earlier try: not this one's answer. A store
        // that stopped before it knew which try it was on says so this way too
        // (an unreadable version, a missing PHP extension), so what it said is
        // kept on the row for whoever looks, without deciding anything.
        if (($report['target'] ?? null) !== $update->rollout->release->version || ($report['attempt'] ?? null) !== $update->id.'-'.$update->attempt) {
            if ($status->isFinished() && $status !== StoreUpdateStatus::Updated) {
                $update->forceFill(['detail' => mb_substr(trim(sprintf(
                    'The store stopped (%s%s)%s',
                    $status->value,
                    $reason === null ? '' : ', '.$reason,
                    $detail === null ? '' : ': '.$detail,
                )), 0, 300)])->save();
            }

            return;
        }

        if ($status === StoreUpdateStatus::Working) {
            $update->forceFill(['status' => $status, 'step' => $report['step'] ?? null])->save();

            // It stopped for lack of time, not of work: carry straight on. About to
            // put the version in place, its visitors are waiting: call it back
            // more than once, in case it is slow.
            $this->callBack($update, ($report['step'] ?? null) === 'swap' ? [4, 9, 18] : [4]);

            return;
        }

        // Only a store that really runs the version has it.
        if ($status === StoreUpdateStatus::Updated && $report['version'] !== $update->rollout->release->version) {
            return;
        }

        if ($status->isFinished()) {
            $update->finish($status, $reason, $detail);

            // The next store begins now, not at the next minute.
            $this->advance->handle();
        }
    }

    /**
     * @param  list<int>  $seconds
     */
    protected function callBack(StoreUpdate $update, array $seconds): void
    {
        foreach ($seconds as $after) {
            AskStoreToUpdate::dispatch($update->id)->delay(now()->addSeconds($after));
        }
    }
}
