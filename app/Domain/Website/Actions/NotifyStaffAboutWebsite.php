<?php

namespace App\Domain\Website\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\WebsiteNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Tell the staff who look after partner websites that one needs a person
 * (2026-12-18): what recovers by itself is never sent here.
 *
 * Once a day for each website and reason, whatever repeats: the notification id
 * is made from them, so a second send writes the same row.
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
    ) {}

    /**
     * @param  array<string, scalar|null>  $details
     */
    public function handle(Website $website, string $reason, array $details = []): void
    {
        try {
            $day = CarbonImmutable::now()->toDateString();
            $permission = PermissionCatalogue::name(PermissionModule::Website, PermissionAction::Edit);

            foreach ($this->recipients->holdersOf($permission) as $recipient) {
                $notification = new WebsiteNeedsAttention($website->name, $website->public_id, $reason, $details);
                $notification->id = Uuid::uuid5(
                    Uuid::NAMESPACE_URL,
                    "feriwala:website.needs_attention:{$website->public_id}:{$reason}:".($details['service'] ?? '').":{$day}:{$recipient->public_id}",
                )->toString();

                Notification::send($recipient, $notification);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
