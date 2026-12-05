<?php

namespace App\Console\Commands;

use App\Domain\Order\Actions\RepairStorefrontProfitDistributions;
use App\Domain\Order\Data\StorefrontProfitRepairOptions;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;

/**
 * Corrects Storefront profits distributed under an older formula (D40,
 * amended 2026-11-29), from each order's frozen figures:
 *
 *     correct profit = final selling price − delivery charge − base cost − tax
 *
 * Read-only unless `--apply`. It never contacts a gateway, courier or SMS
 * service, never edits or deletes a ledger row, never takes a Wallet below zero
 * and never corrects the same order twice; a second `--apply` has no effect.
 * The exit code is non-zero only for technical failures.
 */
class RepairStorefrontProfitDistributionsCommand extends Command
{
    protected $signature = 'storefront-profit:repair-distributions
        {--apply : Move the money (default: a dry run that writes nothing)}
        {--details : List every order, not only the summary}
        {--order= : One order, by its reference}
        {--website= : One Storefront, by its public id}
        {--account= : One Partner, by the business account public id}
        {--from= : Orders placed on or after this date (Y-m-d)}
        {--to= : Orders placed on or before this date (Y-m-d)}
        {--limit= : At most this many profits}
        {--resume= : Continue an interrupted --apply run, by its run id}
        {--export= : Report path inside private storage, without extension}
        {--backfill-wholesale=* : Reviewed backfill for a line placed before the wholesale snapshot: ORDER-REF:UNIT-PRICE, or ORDER-REF:LINE:UNIT-PRICE for an order with several such lines; repeat it for each line. A different figure for a line already recorded corrects it}
        {--allow-loss : Accept a backfill above what the line sold for (with --backfill-wholesale)}
        {--reason= : Why the backfill figure is right (with --backfill-wholesale)}
        {--reference= : The evidence the figure was checked against (with --backfill-wholesale)}';

    protected $description = 'Correct Storefront profits distributed under an older formula (dry run unless --apply)';

    public function handle(RepairStorefrontProfitDistributions $repair): int
    {
        foreach (['from', 'to'] as $date) {
            $value = $this->stringOption($date);

            if ($value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                $this->components->error("--{$date} must be a date as Y-m-d.");

                return self::INVALID;
            }
        }

        $limit = $this->option('limit');

        if ($limit !== null && (! is_numeric($limit) || (int) $limit < 1)) {
            $this->components->error('--limit must be a whole number of at least 1.');

            return self::INVALID;
        }

        $options = new StorefrontProfitRepairOptions(
            apply: (bool) $this->option('apply') || $this->option('resume') !== null,
            order: $this->stringOption('order'),
            website: $this->stringOption('website'),
            account: $this->stringOption('account'),
            from: $this->stringOption('from'),
            to: $this->stringOption('to'),
            limit: $limit === null ? null : (int) $limit,
            resume: $this->stringOption('resume'),
            export: $this->stringOption('export'),
        );

        $this->components->info($options->apply
            ? 'Applying the repair to formula '.RepairStorefrontProfitDistributions::FORMULA_VERSION.'.'
            : 'Dry run: nothing will be written.');

        try {
            $backfills = $this->backfills();

            // Every figure is checked before any is recorded, so a typo in the
            // third leaves the first two unwritten as well.
            foreach ($backfills as [$reference, $line, $unit]) {
                $repair->backfill($reference, $unit, (string) $this->stringOption('reason'), (string) $this->stringOption('reference'), false, $line, (bool) $this->option('allow-loss'));
            }

            foreach ($backfills as [$reference, $line, $unit]) {
                $done = $repair->backfill($reference, $unit, (string) $this->stringOption('reason'), (string) $this->stringOption('reference'), $options->apply, $line, (bool) $this->option('allow-loss'));
                $this->components->twoColumnDetail(
                    "Wholesale backfill {$done['order']} line {$done['line']}",
                    $done['unit_price'].match (true) {
                        $done['corrected'] => ' (corrected)',
                        $done['recorded'] => ' (recorded)',
                        $options->apply => ' (already recorded)',
                        default => ' (dry run: not recorded)',
                    },
                );
            }

            $result = $repair->run($options, $this->option('details') ? fn (string $line) => $this->line($line) : fn (string $line) => $this->output->write('.'));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine(2);

        if ($result['run'] !== null) {
            $this->components->twoColumnDetail('Run', $result['run']);
        }

        foreach ($result['counts'] as $key => $value) {
            $this->components->twoColumnDetail(str_replace('_', ' ', ucfirst($key)), (string) $value);
        }

        $this->newLine();
        $this->components->twoColumnDetail('Report (JSON)', $result['report']['json']);
        $this->components->twoColumnDetail('Report (CSV)', $result['report']['csv']);

        if (! $options->apply) {
            $this->components->info('Dry run: nothing was written. Run again with --apply to make these corrections.');
        }

        return (int) $result['counts']['technical_failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: int|null, 2: string}> order reference, line number or null, unit price
     */
    protected function backfills(): array
    {
        $given = $this->option('backfill-wholesale');

        return array_values(array_map(function (string $backfill): array {
            $parts = explode(':', trim($backfill));

            if (count($parts) === 3 && ctype_digit($parts[1]) && (int) $parts[1] > 0) {
                return [$parts[0], (int) $parts[1], $parts[2]];
            }

            if (count($parts) === 2) {
                return [$parts[0], null, $parts[1]];
            }

            throw new InvalidArgumentException("--backfill-wholesale={$backfill}: give ORDER-REF:UNIT-PRICE or ORDER-REF:LINE:UNIT-PRICE.");
        }, array_filter(array_map('strval', Arr::wrap($given)), fn (string $value) => trim($value) !== '')));
    }

    protected function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
