<?php

namespace App\Domain\Notification\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\Models\Announcement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archives a notification that went out, or deletes one that never did.
 *
 * Archived, it leaves every recipient's bell; an email or SMS already sent
 * cannot be called back, and its record of who it reached stays. A draft or a
 * scheduled one is simply deleted.
 */
class ArchiveAnnouncement
{
    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    public function archive(Announcement $announcement, User $actor): bool
    {
        return DB::transaction(function () use ($announcement, $actor): bool {
            $locked = Announcement::query()->whereKey($announcement->id)->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->status, [AnnouncementStatus::Sending, AnnouncementStatus::Sent], true)) {
                return false;
            }

            $locked->forceFill([
                'status' => AnnouncementStatus::Archived,
                'archived_at' => now(),
                'updated_by' => $actor->id,
            ])->save();

            // Out of the bell: every in-app notice this one left.
            DB::table('notifications')
                ->whereRaw("(data::jsonb ->> 'announcement') = ?", [$locked->public_id])
                ->delete();

            $this->audit->handle(new AuditEntry(
                action: 'notification.announcement_archived',
                actorId: $actor->id,
                auditableType: Announcement::class,
                auditableId: $locked->id,
                after: ['panel' => $locked->panel->value, 'subject' => $locked->email_subject],
                module: 'notification',
            ));

            return true;
        });
    }

    public function delete(Announcement $announcement, User $actor): bool
    {
        return DB::transaction(function () use ($announcement, $actor): bool {
            $locked = Announcement::query()->whereKey($announcement->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->status->isEditable()) {
                return false;
            }

            $this->audit->handle(new AuditEntry(
                action: 'notification.announcement_deleted',
                actorId: $actor->id,
                auditableType: Announcement::class,
                auditableId: $locked->id,
                before: ['panel' => $locked->panel->value, 'status' => $locked->status->value, 'subject' => $locked->email_subject],
                module: 'notification',
            ));

            $locked->delete();

            return true;
        });
    }
}
