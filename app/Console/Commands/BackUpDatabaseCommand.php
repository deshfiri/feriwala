<?php

namespace App\Console\Commands;

use App\Domain\Backup\Actions\TakeDatabaseBackup;
use Illuminate\Console\Command;

/**
 * `php artisan backup:database` — copies the database to the backup bucket
 * unless tonight's copy is there already (D97). The scheduler runs it, in a
 * process of its own; `--waiting` takes the one asked for on the page.
 */
class BackUpDatabaseCommand extends Command
{
    protected $signature = 'backup:database {--waiting : Take the backup asked for in Admin → Backups}';

    protected $description = 'Copy the database to the backup bucket and delete copies kept long enough';

    public function handle(TakeDatabaseBackup $backups): int
    {
        $this->option('waiting') ? $backups->waiting() : $backups->nightly();

        return self::SUCCESS;
    }
}
