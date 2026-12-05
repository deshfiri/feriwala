<?php

namespace App\Console\Commands;

use App\Domain\StoreUpdate\Actions\AdvanceStoreRollout;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * `php artisan store-updates:status` — where every store update stands, for a
 * person who cannot open the page or needs more than it shows: each recent
 * store's status, asks and answers, the store-update jobs waiting or failed,
 * and recent store-update errors in the log (first line each). Reads only;
 * prints no secret, no token and no request body.
 */
class StoreUpdatesStatusCommand extends Command
{
    protected $signature = 'store-updates:status {--rows=15 : How many recent store updates to show}';

    protected $description = 'Show where store updates stand, the jobs behind them and recent errors';

    public function handle(): int
    {
        $this->components->twoColumnDetail('Now', now()->toIso8601String());
        $this->components->twoColumnDetail('Scheduler last looked', (string) (Cache::get(AdvanceStoreRollout::SCHEDULER_SEEN) ?? 'never'));
        $this->components->twoColumnDetail('A worker last asked a store', (string) (Cache::get(AdvanceStoreRollout::WORKER_SEEN) ?? 'never'));
        $this->components->twoColumnDetail('Store updates are asked on queue', (string) config('store_updates.queue'));

        foreach (array_unique(['default', (string) config('store_updates.queue'), 'webhooks', 'payments', 'sms']) as $queue) {
            $this->components->twoColumnDetail("Jobs waiting on \"{$queue}\"", $this->size($queue));
        }

        $this->newLine();
        $this->components->info('Open sendings');

        foreach (StoreRollout::open() as $rollout) {
            $this->line(sprintf('  %s %s %s (%s), started %s', $rollout->public_id, $rollout->kind, $rollout->release->version,
                $rollout->status->value, $rollout->created_at->toDateTimeString()));
        }

        $this->newLine();
        $this->components->info('Recent store updates');
        $this->table(
            ['id', 'store', 'version', 'kind', 'wants', 'status', 'asks', 'asked', 'heard', 'step', 'reason', 'detail'],
            StoreUpdate::query()->with(['website:id,name,domain,subdomain', 'rollout.release'])->latest('id')->limit(max(1, (int) $this->option('rows')))->get()
                ->map(fn (StoreUpdate $update) => [
                    $update->id,
                    mb_substr($update->website->name.' ('.($update->website->domain ?? $update->website->subdomain).')', 0, 40),
                    $update->rollout->release->version,
                    $update->rollout->kind,
                    $update->wants,
                    $update->status->value,
                    $update->asks,
                    $update->asked_at?->toDateTimeString() ?? '-',
                    $update->heard_at?->toDateTimeString() ?? '-',
                    $update->step ?? '-',
                    $update->reason ?? '-',
                    mb_substr((string) $update->detail, 0, 60),
                ])->all(),
        );

        $this->newLine();
        $this->components->info('Failed store-update jobs (newest 5)');

        if (Schema::hasTable('failed_jobs')) {
            foreach (DB::table('failed_jobs')->where('payload', 'like', '%AskStoreToUpdate%')->latest('id')->limit(5)->get(['failed_at', 'exception']) as $failed) {
                $this->line('  '.$failed->failed_at.'  '.mb_substr(strtok((string) $failed->exception, "\n") ?: '', 0, 200));
            }
        }

        $this->newLine();
        $this->components->info('Store-update errors in the log (newest 10, first line each)');

        foreach ($this->logLines() as $line) {
            $this->line('  '.$line);
        }

        return self::SUCCESS;
    }

    protected function size(string $queue): string
    {
        try {
            return (string) Queue::size($queue);
        } catch (Throwable $fault) {
            return 'unknown ('.class_basename($fault).')';
        }
    }

    /**
     * @return list<string>
     */
    protected function logLines(): array
    {
        $file = storage_path('logs/laravel.log');

        if (! is_readable($file)) {
            return [];
        }

        $handle = fopen($file, 'r');

        if ($handle === false) {
            return [];
        }

        // The last 2 MB is plenty for today.
        fseek($handle, max(0, filesize($file) - 2_000_000));
        $found = [];

        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^\[\d{4}-\d\d-\d\d[^\]]*\] \w+\.(ERROR|WARNING|CRITICAL)/', $line) === 1
                && preg_match('/StoreUpdate|AskStore|store.update|banij\/update/i', $line) === 1) {
                $found[] = mb_substr(trim($line), 0, 300);
            }
        }

        fclose($handle);

        return array_slice($found, -10);
    }
}
