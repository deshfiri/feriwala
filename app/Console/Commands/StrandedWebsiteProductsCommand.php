<?php

namespace App\Console\Commands;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * `php artisan websites:stranded-products` — products left on sale on a closed
 * website, and the website that replaced it (2026-12-18).
 *
 * A partner who closed a website and opened another started again with nothing,
 * and the closed website's products went on counting towards their publishing
 * limit. The count is put right by the code; this puts the products back.
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the websites
 * named with `--website`: each is given the products its closed predecessor
 * had on sale, through the same steps a partner takes ({@see CarryOverWebsiteProducts}).
 * It only ever adds: nothing on the named website, and nothing on the closed
 * one, is changed or removed. Running it again adds nothing twice.
 */
class StrandedWebsiteProductsCommand extends Command
{
    protected $signature = 'websites:stranded-products
        {--website=* : Only these open website ids (the replacements)}
        {--apply : Put the products back on the websites named with --website}
        {--as= : Email of the staff member doing it; left out, it is recorded as the system}';

    protected $description = 'List products left on closed websites and where they belong; with --apply, put them on the named websites';

    public function handle(CarryOverWebsiteProducts $carry, Entitlements $entitlements): int
    {
        /** @var list<string> $ids */
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), (array) $this->option('website')))));

        return $this->option('apply') ? $this->apply($carry, $ids) : $this->report($entitlements, $ids);
    }

    /**
     * The open website that took a closed one's place: recorded on it, else
     * the slot it took (audit), else the only open website the account has,
     * when it was opened after the other closed. A website that was already
     * open then is another shop, not a replacement, and is never named here.
     */
    public static function replacementFor(Website $closed): ?Website
    {
        /** @var Website|null $recorded */
        $recorded = Website::query()->open()->where('replaces_website_id', $closed->id)->first();

        if ($recorded !== null) {
            return $recorded;
        }

        $reused = AuditLog::query()
            ->where('action', 'website.allocation_reused')
            ->where('before->website_id', $closed->id)
            ->latest('id')
            ->first();
        $afterId = is_array($reused?->after) ? ($reused->after['website_id'] ?? null) : null;

        if ($afterId !== null) {
            /** @var Website|null $slot */
            $slot = Website::query()->open()->whereKey($afterId)->first();

            if ($slot !== null) {
                return $slot;
            }
        }

        if ($closed->closed_at === null) {
            return null;
        }

        $open = Website::query()->open()->where('business_account_id', $closed->business_account_id)->limit(2)->get();
        $only = $open->count() === 1 ? $open->first() : null;

        return $only !== null && $only->created_at->greaterThanOrEqualTo($closed->closed_at) ? $only : null;
    }

    /**
     * The closed websites an open one took the place of, the last one closed
     * first: a partner may have started again more than once, and the newest
     * shop's prices are the ones to keep.
     *
     * @return Collection<int, Website>
     */
    public static function predecessorsOf(Website $website): Collection
    {
        return Website::query()
            ->where('status', WebsiteStatus::Closed->value)
            ->where('business_account_id', $website->business_account_id)
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Website $closed) => self::replacementFor($closed)?->is($website) ?? false)
            ->values();
    }

    /**
     * @param  list<string>  $ids
     */
    protected function report(Entitlements $entitlements, array $ids): int
    {
        $rows = [];
        $ready = [];

        Website::query()
            ->where('status', WebsiteStatus::Closed->value)
            ->whereIn('id', WebsiteProduct::query()->published()->select('website_id'))
            ->with('businessAccount:id,name')
            ->orderBy('id')
            ->each(function (Website $closed) use (&$rows, &$ready, $ids, $entitlements) {
                $onSale = CarryOverWebsiteProducts::onSaleAt($closed);

                if ($onSale->isEmpty()) {
                    return;
                }

                $target = self::replacementFor($closed);

                if ($ids !== [] && ! in_array($target?->public_id, $ids, true)) {
                    return;
                }

                $there = $target === null ? collect() : CarryOverWebsiteProducts::knownTo($target);
                $missing = $onSale->reject(fn (WebsiteProduct $product) => $there->has($product->product_id))->count();
                $account = $closed->businessAccount;
                $used = WebsiteProduct::query()->forAccount($account)->countingTowardPublishLimit()->count();
                $limit = $entitlements->limit($account, PackageFeature::ProductPublishLimit);

                if ($target !== null && $missing > 0) {
                    $ready[] = $target->public_id;
                }

                $rows[] = [
                    mb_strimwidth($account->name ?? '—', 0, 24, '…'),
                    $closed->public_id,
                    $closed->closed_at?->toDateString() ?? '—',
                    $onSale->count(),
                    $target === null ? 'none found' : $target->public_id.' ('.$target->status->value.')',
                    $onSale->count() - $missing,
                    $missing,
                    $used.' of '.($limit ?? 'unlimited'),
                ];
            });

        if ($rows === []) {
            $this->components->info('No closed website has products left on sale. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(['Business', 'Closed website', 'Closed on', 'On sale there', 'Replaced by', 'Already there', 'To put back', 'Published now'], $rows);
        $this->components->info(sprintf('%d closed website(s) with products left on sale; %d can be put back. Nothing was changed.', count($rows), count(array_unique($ready))));

        if ($ready !== []) {
            $this->line('To put them back: --apply --website='.implode(' --website=', array_unique($ready)));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $ids
     */
    protected function apply(CarryOverWebsiteProducts $carry, array $ids): int
    {
        if ($ids === []) {
            $this->components->error('Name each website to put the products on with --website. Nothing was changed.');

            return self::FAILURE;
        }

        $actor = null;

        if (trim((string) $this->option('as')) !== '') {
            $actor = User::query()->where('email', trim((string) $this->option('as')))->first();

            if ($actor === null) {
                $this->components->error('No user with that email. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $record = [];

        foreach ($ids as $id) {
            /** @var Website|null $website */
            $website = Website::query()->open()->where('public_id', $id)->first();
            $closed = $website === null ? collect() : self::predecessorsOf($website);

            if ($website === null || $closed->isEmpty()) {
                $this->components->warn("{$id}: no open website that took a closed one's place. Left as it was.");

                continue;
            }

            $outcomes = [];

            try {
                foreach ($closed as $one) {
                    $outcomes = [...$outcomes, ...$carry->handle($one, $website, $actor)];
                }
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error("{$id}: stopped ({$exception->getMessage()}). What was already added stays.");
            }

            $record[$id] = ['from' => $closed->pluck('public_id')->all(), 'products' => $outcomes];
            $counts = array_count_values(array_column($outcomes, 'outcome'));

            $this->components->info(sprintf(
                '%s: %d published, %d chosen but not published, %d already there, %d refused.',
                $id,
                $counts[CarryOverWebsiteProducts::PUBLISHED] ?? 0,
                $counts[CarryOverWebsiteProducts::CHOSEN] ?? 0,
                $counts[CarryOverWebsiteProducts::ALREADY_THERE] ?? 0,
                $counts[CarryOverWebsiteProducts::REFUSED] ?? 0,
            ));

            foreach ($outcomes as $outcome) {
                if ($outcome['reason'] !== null) {
                    $this->line("  {$outcome['product']}: {$outcome['outcome']}, {$outcome['reason']}");
                }
            }
        }

        if ($record !== []) {
            $path = storage_path('app/repairs/stranded-products-'.CarbonImmutable::now()->format('Ymd-His').'.json');

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0750, true);
            }

            file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->components->info('What was added, product by product: '.$path);
        }

        return self::SUCCESS;
    }
}
