<?php

namespace App\Domain\ContentLibrary\Jobs;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentCounts;
use App\Models\User;
use App\Notifications\ContentLibrary\ContentReleased;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\InteractsWithQueue;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Tells one batch of accounts' owners of new content (D92), each only when the
 * account may use the Product. The notification's id is made from the release and
 * the person, so a batch that runs again tells nobody twice.
 */
class DeliverContentReleaseNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<int>  $accountIds
     */
    public function __construct(
        public readonly int $releaseId,
        public readonly array $accountIds,
    ) {}

    public function handle(ProductEligibility $eligibility): void
    {
        $release = ContentRelease::query()->with('product')->find($this->releaseId);

        if ($release === null || $release->status !== ContentStatus::Published) {
            return;
        }

        $counts = ContentCounts::byGroup($release->items()->live()->reorder()
            ->selectRaw('type, count(*) as items')->groupBy('type')->toBase()->pluck('items', 'type'));

        if ($counts === []) {
            return;
        }

        foreach (BusinessAccount::query()->with('owner')->whereIn('id', $this->accountIds)->get() as $account) {
            $owner = $account->owner;

            if (! $owner instanceof User || ! $eligibility->usableQuery($account)->whereKey($release->product_id)->exists()) {
                continue;
            }

            $notification = new ContentReleased($release->public_id, $release->product->slug, $release->product->name, $counts);
            $notification->id = Uuid::uuid5(Uuid::NAMESPACE_URL, "banij:content-release:{$release->public_id}:{$owner->public_id}")->toString();

            if (DatabaseNotification::query()->whereKey($notification->id)->exists()) {
                continue;
            }

            try {
                $owner->notifyNow($notification);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
