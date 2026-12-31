<?php

namespace App\Domain\Notification\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\Jobs\DeliverAnnouncement;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sends a draft or scheduled notification now: works out its recipients at this
 * moment, marks it sending, and queues it in batches once that is saved, so no
 * batch runs before its row is in its final state. The row is locked, so a
 * scheduled run and a "Publish now" never both send it.
 */
class PublishAnnouncement
{
    /** Recipients a queued job reaches at a time. */
    public const BATCH = 100;

    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @return bool whether it was published by this call
     */
    public function handle(Announcement $announcement, ?User $actor = null): bool
    {
        $recipients = [];

        $published = DB::transaction(function () use ($announcement, $actor, &$recipients): bool {
            $locked = Announcement::query()->whereKey($announcement->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->status->isEditable()) {
                return false;
            }

            $recipients = $this->recipients($locked->panel, $locked->audience, $locked->account_ids ?? []);

            $locked->forceFill([
                // Nobody to reach is sent at once: nothing is left to wait for.
                'status' => $recipients === [] ? AnnouncementStatus::Sent : AnnouncementStatus::Sending,
                'recipients' => count($recipients),
                'sent_at' => now(),
                'scheduled_at' => null,
                'updated_by' => $actor->id ?? $locked->updated_by,
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: 'notification.announcement_published',
                actorId: $actor?->id,
                actorType: $actor === null ? 'system' : 'user',
                auditableType: Announcement::class,
                auditableId: $locked->id,
                after: [
                    'panel' => $locked->panel->value,
                    'kind' => $locked->kind->value,
                    'locale' => $locked->locale->value,
                    'channels' => $locked->channels,
                    'audience' => $locked->audience->value,
                    'recipients' => $locked->recipients,
                    'subject' => $locked->email_subject,
                ],
                module: 'notification',
            ));

            return true;
        });

        if ($published) {
            DB::afterCommit(function () use ($announcement, $recipients): void {
                foreach (array_chunk($recipients, self::BATCH) as $batch) {
                    DeliverAnnouncement::dispatch($announcement->id, $batch);
                }
            });
        }

        return $published;
    }

    /**
     * Publishes every scheduled notification whose time has come; run each
     * minute by the scheduler.
     *
     * @return int how many it published
     */
    public function due(): int
    {
        $published = 0;

        Announcement::query()
            ->where('status', AnnouncementStatus::Scheduled->value)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->each(function (Announcement $announcement) use (&$published): void {
                $published += $this->handle($announcement) ? 1 : 0;
            });

        return $published;
    }

    /**
     * Who an audience reaches right now: business accounts with an owner for
     * partners, suppliers for vendors.
     *
     * @param  list<int>  $selected
     * @return list<int>
     */
    public function recipients(AnnouncementPanel $panel, AnnouncementAudience $audience, array $selected = []): array
    {
        $query = $panel === AnnouncementPanel::Vendor
            ? Supplier::query()
            : BusinessAccount::query()->whereNotNull('owner_id');

        $statuses = $audience->statuses($panel);

        if ($statuses === null) {
            $query->whereIn('id', $selected === [] ? [0] : $selected);
        } else {
            $query->whereIn('status', $statuses);
        }

        return array_values($query->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
