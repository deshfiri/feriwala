<?php

namespace App\Console\Commands;

use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\WebsiteSuccession;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * `php artisan websites:stranded-products` — products left on sale on a closed
 * website, and the website the partner runs in its place now (D84).
 *
 * A partner who closed a website and opened another started again with nothing,
 * and the closed website's products went on counting towards their publishing
 * limit. The count is put right by the code; this puts the products back.
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the closed
 * websites named with `--closed`: there is no "all", because only a person can
 * tell a shop that was started again from one the partner had finished with.
 * Each one's products go to the website in its place now, through the same steps
 * a partner takes ({@see CarryOverWebsiteProducts}); where time cannot tell
 * which website that is, staff name it with `--to`. It only ever adds: nothing
 * on either website is changed or removed, and a product any shop since has had
 * is left alone. Running it again adds nothing twice, and finishes what an
 * earlier run chose and did not come to publish.
 */
class StrandedWebsiteProductsCommand extends Command
{
    protected $signature = 'websites:stranded-products
        {--closed=* : Only these closed website ids}
        {--apply : Put back what the closed websites named with --closed had on sale}
        {--to= : With one --closed: the open website to put them on, where time cannot tell}';

    protected $description = 'List products left on sale on closed websites and where they belong; with --apply, put back those of the closed websites named';

    public function handle(CarryOverWebsiteProducts $carry, WebsiteSuccession $succession, Entitlements $entitlements): int
    {
        /** @var list<string> $ids */
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), (array) $this->option('closed')))));

        return $this->option('apply')
            ? $this->apply($carry, $succession, $ids)
            : $this->report($carry, $succession, $entitlements, $ids);
    }

    /**
     * @param  list<string>  $ids
     */
    protected function report(CarryOverWebsiteProducts $carry, WebsiteSuccession $succession, Entitlements $entitlements, array $ids): int
    {
        $rows = [];
        $ready = [];

        Website::query()
            ->where('status', WebsiteStatus::Closed->value)
            ->whereIn('id', WebsiteProduct::query()->published()->select('website_id'))
            ->when($ids !== [], fn ($query) => $query->whereIn('public_id', $ids))
            ->with('businessAccount:id,name')
            ->orderBy('id')
            ->each(function (Website $closed) use ($carry, $succession, $entitlements, &$rows, &$ready): void {
                $onSale = $carry->onSaleAt($closed)->count();

                if ($onSale === 0) {
                    return;
                }

                $now = $succession->now($closed);
                $missing = $carry->missing($closed)->count();
                $failed = $now === null ? 0 : count($carry->failedLastTime($closed, $now));
                $account = $closed->businessAccount;
                $limit = $entitlements->limit($account, PackageFeature::ProductPublishLimit);

                if ($now !== null && ($missing > 0 || $failed > 0)) {
                    $ready[] = $closed->public_id;
                }

                $open = $now === null
                    ? Website::query()->open()->where('business_account_id', $closed->business_account_id)->pluck('public_id')->all()
                    : [];

                $rows[] = [
                    mb_strimwidth($account->name ?? '—', 0, 24, '…'),
                    $closed->public_id,
                    mb_strimwidth($closed->name, 0, 20, '…'),
                    $closed->closed_at?->toDateString() ?? 'not recorded',
                    $onSale,
                    $now === null
                        ? ($open === [] ? 'no shop' : 'not clear: '.implode(', ', $open))
                        : sprintf('%s %s (%s, opened %s)', $now->public_id, mb_strimwidth($now->name, 0, 20, '…'), $now->status->value, $now->created_at->toDateString()),
                    $now === null ? '—' : $missing.($failed > 0 ? " (+{$failed} failed last time)" : ''),
                    WebsiteProduct::query()->forAccount($account)->countingTowardPublishLimit()->count().' of '.($limit ?? 'unlimited'),
                ];
            });

        if ($rows === []) {
            $this->components->info('No closed website'.($ids === [] ? '' : ' with those ids').' has products left on sale. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(['Business', 'Closed website', 'Name', 'Closed on', 'On sale there', 'In its place now', 'Never had since', 'Published now'], $rows);
        $this->components->info(sprintf('%d closed website(s) with products left on sale; %d can be put back. Nothing was changed.', count($rows), count($ready)));

        if ($ready !== []) {
            $this->line('To put them back, name the closed websites: --apply --closed='.implode(' --closed=', $ready));
        }

        $this->line('Where the shop in its place is "not clear", a person decides: --apply --closed=<closed> --to=<open website>.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $ids
     */
    protected function apply(CarryOverWebsiteProducts $carry, WebsiteSuccession $succession, array $ids): int
    {
        if ($ids === []) {
            $this->components->error('Name each closed website whose products to put back with --closed. Nothing was changed.');

            return self::FAILURE;
        }

        $to = $this->option('to');
        $to = trim(is_string($to) ? $to : '');
        $named = null;

        if ($to !== '') {
            $named = Website::query()->open()->where('public_id', $to)->first();

            if (count($ids) !== 1 || $named === null) {
                $this->components->error('--to names one open website, for one --closed. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $record = [];
        $wrong = false;

        foreach ($ids as $id) {
            /** @var Website|null $closed */
            $closed = Website::query()->where('status', WebsiteStatus::Closed->value)->where('public_id', $id)->first();
            $inItsPlace = $closed === null ? null : $succession->now($closed);
            $now = $named ?? $inItsPlace;

            $problem = match (true) {
                $closed === null => 'no closed website with that id',
                $now === null => 'the partner has no open website in its place; name one with --to',
                $now->business_account_id !== $closed->business_account_id => 'that website is another account\'s',
                $named !== null && $inItsPlace !== null && ! $inItsPlace->is($named) => "the website in its place is {$inItsPlace->public_id}; --to is only for where that is not clear",
                default => null,
            };

            if ($problem !== null) {
                $this->components->warn("{$id}: {$problem}. Left as it was.");
                $wrong = true;

                continue;
            }

            // Run as the platform; what an earlier run left failed is finished.
            $outcomes = $carry->handle($closed, $now, null, finish: $carry->failedLastTime($closed, $now), named: $named !== null);
            $counts = array_count_values(array_column($outcomes, 'outcome'));
            $record[$id] = ['to' => $now->public_id, 'products' => $outcomes];

            $this->components->info(sprintf(
                '%s to %s: %d on sale, %d for the partner to finish, %d not theirs to sell any more, %d failed.',
                $id,
                $now->public_id,
                $counts[CarryOverWebsiteProducts::PUBLISHED] ?? 0,
                $counts[CarryOverWebsiteProducts::CHOSEN] ?? 0,
                $counts[CarryOverWebsiteProducts::REFUSED] ?? 0,
                $counts[CarryOverWebsiteProducts::FAILED] ?? 0,
            ));

            foreach ($outcomes as $outcome) {
                if ($outcome['outcome'] !== CarryOverWebsiteProducts::PUBLISHED) {
                    $this->line("  {$outcome['product']}: {$outcome['outcome']}, {$outcome['reason']}");
                }
            }

            $wrong = $wrong || isset($counts[CarryOverWebsiteProducts::FAILED]);
        }

        if ($record !== []) {
            $this->components->info('What was added, product by product: '.$this->keep($record));
        }

        // Anything left undone fails the run, so it is looked at.
        return $wrong ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, array{to: string, products: list<array{product: string, outcome: string, reason: string|null}>}>  $record
     */
    protected function keep(array $record): string
    {
        $path = storage_path('app/repairs/stranded-products-'.CarbonImmutable::now()->format('Ymd-His').'.json');

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }

        file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }
}
