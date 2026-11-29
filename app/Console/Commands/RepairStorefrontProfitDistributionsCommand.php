<?php

namespace App\Console\Commands;

use App\Domain\Order\Actions\RepairStorefrontProfitDistributions;
use App\Domain\Order\Data\StorefrontProfitRepairOptions;
use Illuminate\Console\Command;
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
        {--backfill-wholesale= : Reviewed one-time backfill, ORDER-REF:UNIT-PRICE, for a line placed before the wholesale snapshot}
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
            $backfill = $this->stringOption('backfill-wholesale');

            if ($backfill !== null) {
                [$reference, $unit] = array_pad(explode(':', $backfill, 2), 2, '');
                $done = $repair->backfill($reference, $unit, (string) $this->stringOption('reason'), (string) $this->stringOption('reference'), $options->apply);
                $this->components->twoColumnDetail(
                    "Wholesale backfill {$done['order']} line {$done['line']}",
                    $done['unit_price'].($done['recorded'] ? ' (recorded)' : ($options->apply ? ' (already recorded)' : ' (dry run: not recorded)')),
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

    protected function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
