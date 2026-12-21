<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Jobs\DeliverContentReleaseNotification;
use App\Domain\ContentLibrary\Models\ContentRelease;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Tells Partners of a release that has just gone out (D92): one line in the bell
 * for the whole release. Once only: `notified_at` is written under the release's
 * lock before anybody is told. Which of them may use the Product is asked for
 * each account as its batch is sent.
 */
class NotifyPartnersOfRelease
{
    public const BATCH = 100;

    public function __construct(protected DatabaseManager $database) {}

    public function handle(ContentRelease $release): bool
    {
        $claimed = $this->database->transaction(function () use ($release): bool {
            /** @var ContentRelease|null $locked */
            $locked = ContentRelease::query()->lockForUpdate()->find($release->id);

            if ($locked === null
                || $locked->status !== ContentStatus::Published
                || ! $locked->notify_partners
                || $locked->notified_at !== null
                || $locked->source !== ContentRelease::SOURCE_UPLOAD) {
                return false;
            }

            return $locked->forceFill(['notified_at' => CarbonImmutable::now()])->save();
        });

        if ($claimed) {
            DB::afterCommit(fn () => BusinessAccount::query()
                ->whereNotNull('owner_id')
                ->select('id')
                ->chunkById(self::BATCH, fn ($accounts) => DeliverContentReleaseNotification::dispatch(
                    $release->id,
                    array_values($accounts->pluck('id')->map(fn ($id) => (int) $id)->all()),
                )));
        }

        return $claimed;
    }
}
