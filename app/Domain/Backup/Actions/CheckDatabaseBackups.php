<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\Enums\BackupStatus;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Domain\Backup\Policies\BackupPolicy;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Notifications\Backup\DatabaseBackupLate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;

/**
 * Each morning, after the night's last try: tells the Super Admin and whoever
 * manages backups, by email and in the bell, when there is no recent good copy
 * (D97). Asks what is there rather than waiting for a failure to be reported,
 * so a backup that never started is noticed too. Once a day while it lasts.
 */
class CheckDatabaseBackups
{
    public function __construct(
        protected BackupSettings $settings,
        protected NotifyStaffOfSubmission $staff,
    ) {}

    /**
     * @return bool whether staff were told
     */
    public function handle(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if (! $this->isLate($now)) {
            return false;
        }

        $newest = DatabaseBackup::newestGood()?->finished_at;

        foreach ($this->staff->holdersOf(BackupPolicy::permission(PermissionAction::ManageBackups)) as $recipient) {
            $notification = new DatabaseBackupLate($newest?->toIso8601String());
            $notification->id = Uuid::uuid5(Uuid::NAMESPACE_URL, "feriwala:backup.late:{$now->toDateString()}:{$recipient->public_id}")->toString();

            Notification::send($recipient, $notification);
        }

        return true;
    }

    /** Backups are on, the newest good one is too old, and none is being made. */
    public function isLate(CarbonImmutable $now): bool
    {
        if (! $this->settings->isReady()) {
            return false;
        }

        $newest = DatabaseBackup::newestGood()?->finished_at;

        if ($newest?->isAfter($now->subHours((int) config('backup.late_after_hours')))) {
            return false;
        }

        return ! DatabaseBackup::query()
            ->whereIn('status', [BackupStatus::Waiting, BackupStatus::Running])
            ->where('created_at', '>', $now->subHours(2))
            ->exists();
    }
}
