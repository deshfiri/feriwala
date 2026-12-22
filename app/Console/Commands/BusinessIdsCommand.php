<?php

namespace App\Console\Commands;

use App\Domain\Account\BusinessIds\ReplaceBusinessIds;
use App\Support\References\BusinessId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Business IDs (D101): replace every partner's and vendor's earlier ID with
 * `BNJ-P-MMYY-000001` / `BNJ-V-MMYY-000001`.
 *
 * - no option: a dry run. Says what would change and what stops it, writes the
 *   full old-to-new list to storage/app/business-ids on this server, and
 *   changes nothing.
 * - `--apply`: does it, in one transaction, checked before it is kept.
 * - `--check`: how things stand now; changes nothing.
 *
 * What it prints carries no names, emails or old IDs: the full list stays on
 * the server, because this is run from GitHub, whose logs others may read.
 */
class BusinessIdsCommand extends Command
{
    protected $signature = 'business-ids
        {--apply : Replace the IDs (run without it first)}
        {--check : Only check how things stand now}';

    protected $description = 'Replace partner and vendor IDs with business IDs (dry run unless --apply)';

    public function handle(ReplaceBusinessIds $replace): int
    {
        if ($this->option('check')) {
            return $this->checked($replace->check());
        }

        if (! $this->option('apply')) {
            $plan = $replace->plan();
            $this->planned($plan, 'plan');
            $this->components->info('Dry run: nothing was changed.');

            return $plan['problems'] === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $done = $replace->apply();
        } catch (RuntimeException $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->planned($done, 'replaced');
        $this->components->info('Replaced. Every check passed before it was kept:');

        return $this->checked($done['check']);
    }

    /**
     * @param  array{kinds: array<string, array<string, mixed>>, problems: list<string>}  $plan
     */
    protected function planned(array $plan, string $file): void
    {
        $this->table(
            ['', 'Accounts', 'On a business ID already', 'To replace', 'from the old form', 'from empty', 'from another form', 'First new ID', 'Last new ID', 'Next serial'],
            array_map(fn (string $kind) => [
                $kind,
                $plan['kinds'][$kind]['total'],
                $plan['kinds'][$kind]['already'],
                $plan['kinds'][$kind]['to_replace'],
                $plan['kinds'][$kind]['old'],
                $plan['kinds'][$kind]['empty'],
                $plan['kinds'][$kind]['other'],
                $plan['kinds'][$kind]['assignments'][0]['new'] ?? '-',
                $plan['kinds'][$kind]['assignments'][count($plan['kinds'][$kind]['assignments']) - 1]['new'] ?? '-',
                str_pad((string) $plan['kinds'][$kind]['next_serial'], BusinessId::SERIAL_DIGITS, '0', STR_PAD_LEFT),
            ], array_keys($plan['kinds'])),
        );

        foreach ($plan['problems'] as $problem) {
            $this->components->error($problem);
        }

        $path = sprintf('business-ids/%s-%s.csv', $file, now()->format('Ymd-His'));
        $lines = ['kind,account,registered,old_id,new_id'];

        foreach ($plan['kinds'] as $kind => $planned) {
            foreach ($planned['assignments'] as $assignment) {
                $lines[] = implode(',', [$kind, $assignment['public_id'], $assignment['registered'], $assignment['old'] ?? '', $assignment['new']]);
            }
        }

        Storage::disk('local')->put($path, implode("\n", $lines)."\n");
        $this->line('The full list, old ID to new, is on this server: '.Storage::disk('local')->path($path));
    }

    /**
     * @param  array{kinds: array<string, array<string, int>>, problems: list<string>, websites: int, store_connections: int}  $check
     */
    protected function checked(array $check): int
    {
        $this->table(
            ['', 'Accounts', 'On a business ID', 'Old IDs kept privately', 'Next serial'],
            array_map(fn (string $kind) => [$kind, ...array_values($check['kinds'][$kind])], array_keys($check['kinds'])),
        );
        $this->line(sprintf('Websites: %d, every one with its account. Store connections: %d.', $check['websites'], $check['store_connections']));

        foreach ($check['problems'] as $problem) {
            $this->components->error($problem);
        }

        if ($check['problems'] === []) {
            $this->components->info('Every account is on a business ID, none twice.');
        }

        return $check['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
