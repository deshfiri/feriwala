<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\DatabaseDump;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Integrations\Storage\R2Manager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A practice restore of the newest backup (D97): what would be done after a
 * crash, without touching the live database.
 *
 * Takes the copy back out of the bucket, checks it is the very file that was
 * sent, opens it with the saved password and reads it to the end. Then, where
 * the database user may create databases and there is room, puts it into a
 * new database of its own, counts every table against the live one, and
 * deletes that database again whatever happened.
 *
 * @phpstan-type RestoreReport array{
 *     backup: string, made_at: string, bytes: int,
 *     same_file: bool, opens: bool,
 *     restored: bool, restore_skipped: string|null,
 *     tables_backup: int|null, tables_live: int, missing: list<string>,
 *     rows_backup: int|null, rows_live: int|null,
 *     ok: bool,
 *     error?: string,
 * }
 */
class TestRestoringBackup
{
    public function __construct(
        protected BackupSettings $settings,
        protected DatabaseDump $dump,
        protected R2Manager $r2,
    ) {}

    /**
     * @return RestoreReport
     *
     * @throws RuntimeException when there is nothing to try
     */
    public function handle(): array
    {
        $backup = DatabaseBackup::query()->kept()->whereNotNull('object_key')->latest('finished_at')->first();
        $password = $this->settings->password();

        if ($backup === null || $password === null || ! $this->settings->isConfigured()) {
            throw new RuntimeException('There is no backup to try: set up Admin → Backups and let one finish first.');
        }

        $path = tempnam(sys_get_temp_dir(), 'banij-restore-test-');

        if ($path === false) {
            throw new RuntimeException('No room for a temporary file.');
        }

        $live = $this->tables();
        $report = [
            'backup' => (string) $backup->object_key,
            'made_at' => (string) $backup->finished_at?->toIso8601String(),
            'bytes' => (int) $backup->bytes,
            'same_file' => false, 'opens' => false,
            'restored' => false, 'restore_skipped' => null,
            'tables_backup' => null, 'tables_live' => count($live), 'missing' => [],
            'rows_backup' => null, 'rows_live' => null,
            'ok' => false,
        ];

        try {
            $this->r2->fetchFile($this->settings->connection(), (string) $backup->object_key, $path);
            $report['same_file'] = hash_file('sha256', $path) === $backup->sha256;

            $this->dump->check($path, $password);
            $report['opens'] = true;

            $report = $this->restore($report, $path, $password, $live);
        } catch (Throwable $exception) {
            // Said in the report: which step got how far is what matters here.
            $report['error'] = Str::limit(strtok($exception->getMessage(), "\n") ?: '', 200);
        } finally {
            @unlink($path);
        }

        $report['ok'] = $report['same_file'] && $report['opens']
            && ($report['restore_skipped'] !== null || ($report['restored'] && $report['missing'] === []));

        return $report;
    }

    /**
     * @param  RestoreReport  $report
     * @param  array<string, int>  $live
     * @return RestoreReport
     */
    protected function restore(array $report, string $path, string $password, array $live): array
    {
        if (! config('backup.restore_into_database')) {
            $report['restore_skipped'] = 'switched off';

            return $report;
        }

        $size = (int) DB::scalar('select pg_database_size(current_database())');
        $free = @disk_free_space(sys_get_temp_dir());

        // Nowhere near the live database's room, or the server could fill up.
        if (in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true) && $free !== false && $free < 2 * $size + 1024 ** 3) {
            $report['restore_skipped'] = 'not enough free disk space for a second copy of the database';

            return $report;
        }

        $name = 'banij_restore_test_'.Str::lower(Str::random(8));

        try {
            DB::statement('create database "'.$name.'"');
        } catch (Throwable $exception) {
            $report['restore_skipped'] = 'the database user may not create databases ('.Str::limit(strtok($exception->getMessage(), "\n") ?: '', 120).')';

            return $report;
        }

        try {
            $this->dump->restoreInto($path, $password, $name);
            $report['restored'] = true;

            Config::set('database.connections.restore_test', [...DB::connection()->getConfig(), 'database' => $name, 'search_path' => 'public']);
            $restored = $this->tables('restore_test');

            $report['tables_backup'] = count($restored);
            $report['missing'] = array_values(array_diff(array_keys($live), array_keys($restored)));
            $report['rows_backup'] = array_sum($restored);
            $report['rows_live'] = array_sum(array_intersect_key($live, $restored));
        } finally {
            DB::purge('restore_test');
            DB::statement('drop database if exists "'.$name.'"');
        }

        return $report;
    }

    /**
     * Banij's tables and how many rows each has.
     *
     * @return array<string, int>
     */
    protected function tables(?string $connection = null): array
    {
        $database = DB::connection($connection);
        $tables = [];

        foreach ($database->select("select table_name from information_schema.tables where table_schema = current_schema() and table_type = 'BASE TABLE' order by 1") as $row) {
            $tables[(string) $row->table_name] = (int) $database->scalar('select count(*) from "'.str_replace('"', '""', (string) $row->table_name).'"');
        }

        return $tables;
    }
}
