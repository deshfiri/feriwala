<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Backup\BackupKey;
use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\DatabaseDump;
use App\Domain\Backup\Enums\BackupStatus;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Integrations\Storage\R2Manager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies the database to the backup bucket (D97): dumped and locked in one go,
 * read back in full to prove it opens, sent, and counted there. Then copies
 * that were kept long enough are deleted.
 *
 * A copy counts only when all of that worked. Whatever goes wrong is written on
 * its row for the page, and staff hear of it from {@see CheckDatabaseBackups}
 * if no later try that night succeeds.
 */
class TakeDatabaseBackup
{
    protected const LOCK = 'backup:database';

    public function __construct(
        protected BackupSettings $settings,
        protected DatabaseDump $dump,
        protected R2Manager $r2,
        protected DeleteOldBackups $deleteOld,
    ) {}

    /** The ones asked for on the page. */
    public function waiting(): void
    {
        $this->alone(function (): void {
            /** @var DatabaseBackup|null $backup */
            $backup = DatabaseBackup::query()->where('status', BackupStatus::Waiting)->oldest('id')->first();

            if ($backup !== null) {
                $this->take($backup);
            }
        });
    }

    /** Tonight's, unless there is one already or backups are off. */
    public function nightly(): void
    {
        $this->alone(function (): void {
            $tonight = CarbonImmutable::now(config('app.timezone'))->startOfDay()->addHours((int) config('backup.first_hour'));

            if (! $this->settings->isReady() || DatabaseBackup::newestGood()?->finished_at?->greaterThanOrEqualTo($tonight)) {
                return;
            }

            $this->take(DatabaseBackup::query()->create(['status' => BackupStatus::Waiting]));
        });
    }

    protected function take(DatabaseBackup $backup): void
    {
        $backup->transitionTo(BackupStatus::Running)->forceFill(['started_at' => now()])->save();

        $path = tempnam(sys_get_temp_dir(), 'banij-backup-');

        try {
            $password = $this->settings->password();

            if (! $this->settings->isReady() || $password === null || $path === false) {
                throw new \RuntimeException((string) __('backups.errors.not_set_up'));
            }

            $connection = $this->settings->connection();
            $key = BackupKey::at(CarbonImmutable::now());

            $this->dump->into($path, $password);
            $this->dump->check($path, $password);
            $this->r2->sendFile($connection, $path, $key);

            clearstatcache(true, $path);

            $backup->transitionTo(BackupStatus::Done)->forceFill([
                'object_key' => $key,
                'bytes' => filesize($path),
                'sha256' => hash_file('sha256', $path),
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            $this->failed($backup, $exception->getMessage());
            report($exception);

            return;
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }

        // The copy is safe already: trouble deleting old ones must not call it failed.
        try {
            $this->deleteOld->handle();
        } catch (Throwable $exception) {
            Log::warning('Old database backups could not be deleted.', ['error' => $exception->getMessage()]);
            report($exception);
        }
    }

    protected function failed(DatabaseBackup $backup, string $why): void
    {
        $backup->transitionTo(BackupStatus::Failed)->forceFill([
            'error' => mb_strimwidth($why, 0, 500, '…'),
            'finished_at' => now(),
        ])->save();
    }

    /** One at a time, and never leaving "running" behind from a process that was killed. */
    protected function alone(callable $work): void
    {
        $seconds = 3 * (int) config('backup.timeout_seconds');

        Cache::lock(self::LOCK, $seconds)->get(function () use ($work): void {
            // The lock is ours, so nothing marked running is running any more.
            DatabaseBackup::query()->where('status', BackupStatus::Running)->get()
                ->each(fn (DatabaseBackup $left) => $this->failed($left, (string) __('backups.errors.interrupted')));

            $work();
        });
    }
}
