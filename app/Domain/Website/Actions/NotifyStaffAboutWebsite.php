<?php

namespace App\Domain\Website\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Notifications\Website\WebsiteNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Tell the staff who look after partner websites of a major problem only
 * (2026-12-18, Project Owner: "only if a major issue"): a store that has
 * received nothing for a day after every repair was tried, and a domain or
 * hosting date on its last day or ended. Everything that puts itself right,
 * or only slows updates down, is shown on the Websites page and never sent.
 *
 * **Once a week for each website and reason**, however often it is asked: the
 * week's slot is claimed before anything is sent, and a second ask finds it
 * taken. Health is worked out every few minutes and after every delivery, so
 * without the claim a website in trouble would email every few minutes. The
 * notification id is made from the same parts, so a bell row is never written
 * twice either.
 *
 * Every deploy empties the cache, and with it the week's slot, so the stored
 * bell row is checked too: whoever already has this week's notice is not
 * emailed again (2026-12-18, after a deploy re-sent it and the repeat rows failed).
 */
class NotifyStaffAboutWebsite
{
    /** Nothing has been heard from its store for hours, and deliveries fail. */
    public const FAILING = 'failing';

    /**
     * Its store is running, but no update has reached it for a day. No longer
     * sent (updates lag, nothing stops); kept so earlier bell rows still read.
     */
    public const NOT_RECEIVING = 'not_receiving';

    /** The same website and reason is told of at most once in this many days. */
    public const QUIET_DAYS = 7;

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
            // The week this falls in, counted the same everywhere, so the id below
            // is the same for every ask within it.
            $now = CarbonImmutable::now();
            $week = intdiv($now->getTimestamp(), self::QUIET_DAYS * 86400);
            $slot = "website-attention-weekly:{$website->public_id}:{$reason}:".($details['service'] ?? '');

            if (! $this->cache->store()->add($slot, true, $now->addDays(self::QUIET_DAYS))) {
                return;
            }

            $permission = PermissionCatalogue::name(PermissionModule::Website, PermissionAction::Edit);

            foreach ($this->recipients->holdersOf($permission) as $recipient) {
                $id = $this->noticeId($website, $reason, $details, $week, $recipient);

                // A deploy clears the cache, and with it the claim above: the
                // bell row is the record that survives, so one already written
                // means this was told this week, by email too (2026-12-18: two
                // deploys sent every alert twice). Weeks turn over at a fixed
                // moment, so a notice from just before it has last week's id:
                // that one counts too until it is seven days old. An hour less,
                // because the row is written a little after the claim is taken.
                $told = DatabaseNotification::query()->whereKey($id)->exists()
                    || DatabaseNotification::query()
                        ->whereKey($this->noticeId($website, $reason, $details, $week - 1, $recipient))
                        ->where('created_at', '>', $now->subDays(self::QUIET_DAYS)->addHour())
                        ->exists();

                if ($told) {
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

    /**
     * @param  array<string, scalar|null>  $details
     */
    protected function noticeId(Website $website, string $reason, array $details, int $week, User $recipient): string
    {
        return Uuid::uuid5(
            Uuid::NAMESPACE_URL,
            "feriwala:website.needs_attention:{$website->public_id}:{$reason}:".($details['service'] ?? '').":week-{$week}:{$recipient->public_id}",
        )->toString();
    }
}
