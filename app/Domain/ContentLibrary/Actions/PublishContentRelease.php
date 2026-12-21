<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Puts a release in front of Partners (D92): a draft, a scheduled one whose time
 * has come, or one taken down before.
 *
 * Serials are given here and nowhere earlier, so a draft that is thrown away
 * leaves no hole. Everything is read again under the release's lock: pressed
 * twice, or by a person and the scheduler at once, it goes out once.
 */
class PublishContentRelease
{
    public function __construct(
        protected ContentNumbers $numbers,
        protected NotifyPartnersOfRelease $notify,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  User|null  $actor  null when its scheduled time came
     */
    public function handle(?User $actor, ContentRelease $release): ContentRelease
    {
        if ($actor !== null) {
            ContentLibraryPolicy::authorize(ContentLibraryPolicy::canPublish($actor), 'You may not publish library content.');
        }

        return $this->database->transaction(function () use ($actor, $release): ContentRelease {
            /** @var ContentRelease $locked */
            $locked = ContentRelease::query()->lockForUpdate()->findOrFail($release->id);

            if ($locked->status === ContentStatus::Published) {
                return $locked;
            }

            // The scheduler only publishes what is still scheduled, and due.
            if ($actor === null && ($locked->status !== ContentStatus::Scheduled || $locked->scheduled_at?->isFuture() !== false)) {
                return $locked;
            }

            $items = $locked->items()->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new InvalidArgumentException((string) __('content_library.errors.nothing_to_publish'));
            }

            $now = CarbonImmutable::now();

            // By type name, so two releases of one product never wait for each other's.
            foreach ($items->whereNull('serial')->groupBy(fn (ContentItem $item) => $item->type->value)->sortKeys() as $type => $ofType) {
                $serials = $this->numbers->next($locked->product_id, ContentType::from((string) $type), $ofType->count());

                foreach ($ofType->values() as $place => $item) {
                    $item->serial = $serials[$place];
                }
            }

            foreach ($items as $item) {
                // One that was put back by itself is out already.
                if ($item->status !== ContentStatus::Published) {
                    $item->transitionTo(ContentStatus::Published);
                }

                $item->forceFill(['published_at' => $item->published_at ?? $now])->save();
            }

            $locked->transitionTo(ContentStatus::Published)->forceFill([
                'published_at' => $locked->published_at ?? $now,
                'scheduled_at' => null,
                'updated_by' => $actor->id ?? $locked->updated_by,
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: 'content_library.published',
                actorId: $actor?->id,
                actorType: $actor === null ? 'system' : 'user',
                auditableType: ContentRelease::class,
                auditableId: $locked->id,
                after: ['product_id' => $locked->product_id, 'items' => $items->map(fn (ContentItem $item) => "{$item->type->value} {$item->serial}")->all()],
                module: 'content_library',
            ));

            DB::afterCommit(fn () => $this->notify->handle($locked));

            return $locked;
        });
    }
}
