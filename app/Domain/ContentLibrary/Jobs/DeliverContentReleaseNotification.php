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
use Illuminate\Database\UniqueConstraintViolationException;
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

        // Put out for several Products at once it is one piece of news: each owner
        // hears of the first Product they may use, and how many more.
        $releases = $release->batch === null
            ? collect([$release])
            : ContentRelease::query()->live()->with('product')->where('batch', $release->batch)->orderBy('id')->get();

        foreach (BusinessAccount::query()->with('owner')->whereIn('id', $this->accountIds)->get() as $account) {
            $owner = $account->owner;

            if (! $owner instanceof User) {
                continue;
            }

            $usable = $eligibility->usableQuery($account)->whereKey($releases->pluck('product_id'))->pluck('id');
            $theirs = $releases->whereIn('product_id', $usable);
            $first = $theirs->first();

            if ($first === null) {
                continue;
            }

            $notification = new ContentReleased($first->public_id, $first->product->slug, $first->product->name, $counts, $theirs->count() - 1);
            $notification->id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'banij:content-release:'.($release->batch ?? $release->public_id).":{$owner->public_id}")->toString();

            if (DatabaseNotification::query()->whereKey($notification->id)->exists()) {
                continue;
            }

            try {
                $owner->notifyNow($notification);
            } catch (UniqueConstraintViolationException) {
                // Told by another release of the same press, at this very moment.
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
