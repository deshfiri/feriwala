<?php

namespace App\Domain\Website\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\WebsiteNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Tell the staff who look after partner websites that one needs a person
 * (2026-12-18): what recovers by itself is never sent here.
 *
 * **Once a day for each website and reason**, however often it is asked: the
 * day's slot is claimed before anything is sent, and a second ask finds it
 * taken. Health is worked out every few minutes and after every delivery, so
 * without the claim a website in trouble would email every few minutes. The
 * notification id is made from the same parts, so a bell row is never written
 * twice either.
 *
 * Every deploy empties the cache, and with it the day's slot, so the stored
 * bell row is checked too: whoever already has today's notice is not emailed
 * again (2026-12-18, after a deploy re-sent it and the repeat rows failed).
 */
class NotifyStaffAboutWebsite
{
    /** Nothing has been heard from its store for hours, and deliveries fail. */
    public const FAILING = 'failing';

    /** Its store is running, but no update has reached it for a day. */
    public const NOT_RECEIVING = 'not_receiving';

    /** A domain or hosting term falls due soon. */
    public const TERM_DUE = 'term_due';

    /** A domain or hosting term has ended; the website is kept serving. */
    public const TERM_ENDED = 'term_ended';

    public function __construct(
        protected NotifyStaffOfSubmission $recipients,
        protected CacheFactory $cache,
    ) {}

    /**
     * @param  array<string, scalar|null>  $details
     */
    public function handle(Website $website, string $reason, array $details = []): void
    {
        try {
            $day = CarbonImmutable::now()->toDateString();
            $slot = "website-attention:{$website->public_id}:{$reason}:".($details['service'] ?? '').":{$day}";

            if (! $this->cache->store()->add($slot, true, CarbonImmutable::now()->addDays(2))) {
                return;
            }

            $permission = PermissionCatalogue::name(PermissionModule::Website, PermissionAction::Edit);

            foreach ($this->recipients->holdersOf($permission) as $recipient) {
                $id = Uuid::uuid5(
                    Uuid::NAMESPACE_URL,
                    "feriwala:website.needs_attention:{$website->public_id}:{$reason}:".($details['service'] ?? '').":{$day}:{$recipient->public_id}",
                )->toString();

                if (DatabaseNotification::query()->whereKey($id)->exists()) {
                    continue;
                }

                $notification = new WebsiteNeedsAttention($website->name, $website->public_id, $reason, $details);
                $notification->id = $id;

                Notification::send($recipient, $notification);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
