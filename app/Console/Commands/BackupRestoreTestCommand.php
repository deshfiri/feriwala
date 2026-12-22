<?php

namespace App\Console\Commands;

use App\Domain\Backup\Actions\TestRestoringBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * `php artisan backup:restore-test` — a practice restore of the newest backup
 * (D97), never touching the live database. The `backup-restore-test` workflow
 * runs it on the server. Prints counts only, never what is in a table.
 */
class BackupRestoreTestCommand extends Command
{
    protected $signature = 'backup:restore-test';

    protected $description = 'Take the newest backup out of the bucket, open it and restore it into a temporary database';

    public function handle(TestRestoringBackup $test): int
    {
        try {
            $report = $test->handle();
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $yes = fn (bool $value): string => $value ? 'yes' : 'NO';

        $this->components->twoColumnDetail('Backup', $report['backup']);
        $this->components->twoColumnDetail('Made', $report['made_at']);
        $this->components->twoColumnDetail('Size', number_format($report['bytes'] / 1e6, 1).' MB');
        $this->components->twoColumnDetail('Is the file that was sent', $yes($report['same_file']));
        $this->components->twoColumnDetail('Opens with the saved password, read to the end', $yes($report['opens']));

        if ($report['restore_skipped'] !== null) {
            $this->components->twoColumnDetail('Restored into a test database', 'skipped: '.$report['restore_skipped']);
        } elseif ($report['opens']) {
            $this->components->twoColumnDetail('Restored into a test database (deleted again)', $yes($report['restored']));
            $this->components->twoColumnDetail('Tables in the backup / live now', $report['tables_backup'].' / '.$report['tables_live']);
            $this->components->twoColumnDetail('Rows in the backup / live now', number_format((int) $report['rows_backup']).' / '.number_format((int) $report['rows_live']));

            if ($report['missing'] !== []) {
                $this->components->twoColumnDetail('Tables missing from the backup', implode(', ', $report['missing']));
            }
        }

        if (isset($report['error'])) {
            $this->components->twoColumnDetail('Stopped by', $report['error']);
        }

        Log::info('Backup restore test.', $report);

        match (true) {
            ! $report['ok'] => $this->components->error($report['opens']
                ? 'The backup could NOT be restored as it should. See above.'
                : 'The backup could NOT be opened: wrong password, a damaged file, or it is not the file that was sent.'),
            $report['restored'] => $this->components->info('The backup can be restored: it was, into a test database, and that database is deleted again.'),
            default => $this->components->warn('The backup opens and reads to the end, but a full restore was not tried: '.$report['restore_skipped'].'.'),
        };

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
