<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Backup\BackupKey;
use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Integrations\Storage\R2Manager;
use Carbon\CarbonImmutable;

/**
 * Deletes copies from the bucket once they are older than the days set in
 * Admin → Backups (D97). Runs after every good backup.
 *
 * Goes by what is in the bucket, so nothing is left there for ever because
 * Banij lost track of it. The newest few always stay, and so does any file that
 * is not one of these copies.
 */
class DeleteOldBackups
{
    public function __construct(
        protected BackupSettings $settings,
        protected R2Manager $r2,
    ) {}

    /**
     * @return list<string> what was deleted
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $connection = $this->settings->connection();
        $old = $this->tooOld($this->r2->keysIn($connection, BackupKey::FOLDER), $now ?? CarbonImmutable::now());

        foreach ($old as $key) {
            $this->r2->deleteKey($connection, $key);
            DatabaseBackup::query()->where('object_key', $key)->update(['removed_at' => now()]);
        }

        return $old;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    protected function tooOld(array $keys, CarbonImmutable $now): array
    {
        $before = $now->subDays($this->settings->keepDays());

        return array_values(collect($keys)
            ->filter(fn (string $key) => BackupKey::madeAt($key) !== null)
            ->sortDesc()
            ->skip((int) config('backup.always_keep'))
            ->filter(fn (string $key) => BackupKey::madeAt($key)?->isBefore($before) === true)
            ->all());
    }
}
