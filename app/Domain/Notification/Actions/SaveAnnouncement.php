<?php

namespace App\Domain\Notification\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\Models\Announcement;
use App\Models\User;
use App\Support\Localization\Locale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Keeps a notification as a draft, or scheduled for a time, written and changed
 * as often as needed until it goes out. One that is sending, sent or archived
 * is never changed: what reached people stays as it was.
 */
class SaveAnnouncement
{
    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{kind: AnnouncementKind, locale: Locale, channels: list<string>, audience: AnnouncementAudience, account_ids: list<int>, email_subject: ?string, email_body: ?string, sms_body: ?string, scheduled_at: ?CarbonImmutable}  $input
     */
    public function handle(User $actor, AnnouncementPanel $panel, array $input, ?Announcement $announcement = null): Announcement
    {
        return DB::transaction(function () use ($actor, $panel, $input, $announcement): Announcement {
            if ($announcement !== null) {
                $announcement = Announcement::query()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();

                if (! $announcement->status->isEditable()) {
                    throw new InvalidArgumentException('This notification has gone out and can no longer be changed.');
                }
            }

            $before = $announcement?->only(['kind', 'locale', 'channels', 'audience', 'email_subject', 'status', 'scheduled_at']);

            $values = [
                'kind' => $input['kind'],
                'locale' => $input['locale'],
                'channels' => array_values(array_intersect(Announcement::CHANNELS, $input['channels'])),
                'audience' => $input['audience'],
                'account_ids' => $input['audience'] === AnnouncementAudience::Selected ? $input['account_ids'] : null,
                'email_subject' => $input['email_subject'],
                'email_body' => $input['email_body'],
                'sms_body' => $input['sms_body'],
                'status' => $input['scheduled_at'] === null ? AnnouncementStatus::Draft : AnnouncementStatus::Scheduled,
                'scheduled_at' => $input['scheduled_at'],
                'updated_by' => $actor->id,
            ];

            if ($announcement === null) {
                $announcement = Announcement::create([...$values, 'panel' => $panel, 'created_by' => $actor->id]);
            } else {
                $announcement->fill($values)->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'notification.announcement_saved',
                actorId: $actor->id,
                auditableType: Announcement::class,
                auditableId: $announcement->id,
                before: $before,
                after: [
                    'panel' => $panel->value,
                    'kind' => $announcement->kind->value,
                    'locale' => $announcement->locale->value,
                    'status' => $announcement->status->value,
                    'scheduled_at' => $announcement->scheduled_at?->toIso8601String(),
                    'subject' => $announcement->email_subject,
                ],
                module: 'notification',
            ));

            return $announcement;
        });
    }
}
