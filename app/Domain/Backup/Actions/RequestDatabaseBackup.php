<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\Enums\BackupStatus;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * "Back up now" (D97). Only leaves word: the scheduler takes the copy within a
 * minute, in a process of its own. A queue worker stops a job after 60 seconds,
 * which a growing database would one day pass.
 */
class RequestDatabaseBackup
{
    public function __construct(
        protected BackupSettings $settings,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $actor): DatabaseBackup
    {
        if (! $this->settings->isReady()) {
            throw ValidationException::withMessages(['backup' => __('backups.errors.not_set_up')]);
        }

        /** @var DatabaseBackup|null $underWay */
        $underWay = DatabaseBackup::query()->whereIn('status', [BackupStatus::Waiting, BackupStatus::Running])->latest('id')->first();

        return $underWay ?? DatabaseBackup::query()->create(['status' => BackupStatus::Waiting, 'requested_by' => $actor->id]);
    }
}
