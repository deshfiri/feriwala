<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Remembers what a Partner has seen and saved (D92). Opening the library sees
 * nothing: an item is seen when it is previewed, downloaded, copied or opened.
 */
class RecordContentUse
{
    /**
     * @param  list<int>  $itemIds
     */
    public function seen(User $user, ?BusinessAccount $account, array $itemIds): void
    {
        $now = now();

        foreach (array_chunk($itemIds, 500) as $ids) {
            DB::table('content_views')->insertOrIgnore(array_map(fn (int $id) => [
                'user_id' => $user->id,
                'content_item_id' => $id,
                'business_account_id' => $account?->id,
                'viewed_at' => $now,
            ], $ids));
        }
    }

    /**
     * @param  list<int>  $itemIds
     * @param  'single'|'archive'  $kind
     */
    public function downloaded(User $user, ?BusinessAccount $account, array $itemIds, string $kind): void
    {
        $now = now();

        DB::transaction(function () use ($user, $account, $itemIds, $kind, $now): void {
            foreach (array_chunk($itemIds, 500) as $ids) {
                DB::table('content_downloads')->insert(array_map(fn (int $id) => [
                    'content_item_id' => $id,
                    'user_id' => $user->id,
                    'business_account_id' => $account?->id,
                    'kind' => $kind,
                    'downloaded_at' => $now,
                ], $ids));

                // In one order, so two downloads of the same files never wait on each other.
                DB::table('content_items')
                    ->whereIn('id', ContentItem::query()->select('id')->whereIn('id', $ids)->orderBy('id')->lockForUpdate())
                    ->increment('downloads_count');
            }
        });

        $this->seen($user, $account, $itemIds);
    }

    public function allRead(User $user): void
    {
        DB::table('content_readers')->upsert(['user_id' => $user->id, 'all_read_at' => now()], ['user_id'], ['all_read_at']);
    }
}
