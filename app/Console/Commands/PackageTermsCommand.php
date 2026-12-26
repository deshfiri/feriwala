<?php

namespace App\Console\Commands;

use App\Domain\Package\Actions\ApplyPackageTerms;
use App\Domain\Package\Models\Package;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Gives a package's current customers what the package says today (D136),
 * through {@see ApplyPackageTerms}.
 *
 * - no option: a dry run. Counts who would move and what would change, writes
 *   the full list to storage/app/private/package-terms on this server, changes nothing.
 * - `--apply`: makes the move and prints the batch to undo it with.
 * - `--undo=BATCH`: puts back the copies and dates that batch replaced.
 *
 * What it prints carries no names: the full list stays on the server, because
 * this is run from GitHub, whose logs others may read.
 */
class PackageTermsCommand extends Command
{
    protected $signature = 'packages:apply-terms
        {package? : The package\'s slug}
        {--apply : Make the move (run without it first)}
        {--undo= : Put back what this batch changed}';

    protected $description = 'Give a package\'s current customers its current terms (dry run unless --apply)';

    public function handle(ApplyPackageTerms $terms): int
    {
        $batch = $this->option('undo');

        if (is_string($batch) && $batch !== '') {
            $undone = $terms->undo($batch);
            $this->components->info("Put back {$undone['restored']} customer(s) from batch {$batch}.");

            return self::SUCCESS;
        }

        $slug = $this->argument('package');
        $package = is_string($slug) ? Package::query()->where('slug', $slug)->first() : null;

        if ($package === null) {
            $this->components->error('Name a package by its slug. Packages: '.Package::query()->orderBy('sort_order')->pluck('slug')->join(', '));

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $preview = $terms->preview($package);
            $file = $this->keep('preview', $preview);

            $this->components->twoColumnDetail('Package', $preview['package'].($preview['lifetime'] ? ' (lifetime)' : ''));
            $this->components->twoColumnDetail('Customers who would move', (string) count($preview['moving']));
            $this->components->twoColumnDetail('Unpaid sign-ups who would get the new terms', (string) count($preview['unpaid']));
            $this->components->twoColumnDetail('Skipped', (string) count($preview['skipped']));
            $this->summarise($preview['moving'], $preview['skipped']);
            $this->components->info("Dry run: nothing was changed. The full list is on the server at {$file}.");

            return self::SUCCESS;
        }

        $done = $terms->apply($package);
        $file = $this->keep('applied', $done);

        $this->components->twoColumnDetail('Moved', (string) $done['moved']);
        $this->components->twoColumnDetail('Already on these terms', (string) $done['unchanged']);
        $this->components->twoColumnDetail('Unpaid renewals cancelled', (string) $done['renewals_cancelled']);
        $this->components->twoColumnDetail('Unpaid sign-ups given the new terms', (string) $done['unpaid_moved']);
        $this->components->twoColumnDetail('Skipped', (string) count($done['skipped']));
        $this->components->info("Done. To undo it: packages:apply-terms --undo={$done['batch']}. Kept at {$file}.");

        return self::SUCCESS;
    }

    /**
     * Counts only: by status, by end date, by each change, and why any were
     * skipped.
     *
     * @param  array<int, array<string, mixed>>  $moving
     * @param  array<int, array<string, mixed>>  $skipped
     */
    protected function summarise(array $moving, array $skipped): void
    {
        $count = fn (array $values) => collect($values)->countBy()->sortKeys()->all();

        foreach ([
            'By status' => $count(array_column($moving, 'status')),
            'Ending' => $count(array_map(fn ($line) => $line['ends'] === 'never' ? 'never' : 'has an end date', $moving)),
            'Changes' => $count(array_merge(...array_map(fn ($line) => $line['changes'], $moving ?: [['changes' => []]]))),
            'Skipped because' => $count(array_column($skipped, 'reason')),
        ] as $heading => $counts) {
            $this->line('');
            $this->line("  <options=bold>{$heading}</>");

            if ($counts === []) {
                $this->line('    none');
            }

            foreach ($counts as $label => $number) {
                $this->components->twoColumnDetail('    '.$label, (string) $number);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    protected function keep(string $kind, array $report): string
    {
        $path = 'package-terms/'.now()->format('Ymd-His')."-{$kind}.json";
        Storage::disk('local')->put($path, (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return Storage::disk('local')->path($path);
    }
}
