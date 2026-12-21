<?php

namespace App\Domain\Catalog\Search;

use App\Domain\Catalog\Models\SearchWordGroup;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use stdClass;
use Throwable;

/**
 * The words each product is found by (D98), made from its name, BPCs, brand,
 * category and variations.
 *
 * Kept in step by looking, not by being told: a product changed since its words
 * were made is made again before the next search reads them, whichever screen,
 * import or bulk edit changed it. The scheduler does the same every minute, so a
 * search rarely has anything to do, and everything is made afresh each night.
 */
class ProductSearchIndex
{
    /** Products made at one go. */
    private const AT_ONCE = 200;

    private const MOST_WORDS = 400;

    /** One maker at a time; anybody else searches what is there. */
    private const LOCK = 971_001;

    public function __construct(
        protected DatabaseManager $database,
        protected Cache $cache,
    ) {}

    /** Make again what changed. Never the reason a search fails. */
    public function refresh(): int
    {
        try {
            $made = 0;

            do {
                $some = $this->database->transaction(fn (): int => $this->makeSome());
                $made += $some;
            } while ($some === self::AT_ONCE);

            return $made;
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }

    /** Make everything again: a category moved under another, say, changes no product. */
    public function rebuild(): int
    {
        $this->database->table('product_search_documents')->update(['source_at' => CarbonImmutable::createFromTimestamp(0)]);

        return $this->refresh();
    }

    /**
     * Every word some product is found by, once.
     *
     * @return list<array{string, string, string}> the word, in Latin letters, its sound
     */
    public function vocabulary(): array
    {
        $stamp = $this->database->table('product_search_documents')->selectRaw('COUNT(*) AS made, MAX(indexed_at) AS latest')->first();

        return $this->cache->remember(
            'product-search:words:'.md5(($stamp->made ?? 0).'|'.($stamp->latest ?? '')),
            now()->addDay(),
            fn (): array => array_values($this->database->table('product_search_words')->distinct()->orderBy('word')->get(['word', 'latin', 'sound'])
                ->map(fn (stdClass $row): array => [(string) $row->word, (string) $row->latin, (string) $row->sound])->all()),
        );
    }

    /**
     * Staff's words that mean the same, ready to compare.
     *
     * @return list<list<array{string, string, string}>>
     */
    public function groups(): array
    {
        $stamp = $this->database->table('search_word_groups')->selectRaw('COUNT(*) AS kept, MAX(updated_at) AS latest, SUM(LENGTH(words::text)) AS size')->first();

        return $this->cache->remember(
            'product-search:groups:'.md5(json_encode($stamp, JSON_THROW_ON_ERROR)),
            now()->addDay(),
            fn (): array => array_values(SearchWordGroup::query()->orderBy('id')->get()
                ->map(fn (SearchWordGroup $group): array => array_values(array_map($this->compared(...), array_unique(array_map(SearchText::joined(...), $group->words)))))
                ->all()),
        );
    }

    /** @return array{string, string, string} */
    protected function compared(string $word): array
    {
        $latin = SearchText::latin($word);

        return [$word, $latin, SearchText::sound($latin)];
    }

    protected function makeSome(): int
    {
        $products = $this->changed();

        if ($products->isEmpty() || ! $this->database->selectOne('SELECT pg_try_advisory_xact_lock(?) AS mine', [self::LOCK])->mine) {
            return 0;
        }

        $ids = $products->pluck('id')->all();
        $codes = $this->database->table('product_variants')->whereIn('product_id', $ids)->where('is_active', true)->get(['product_id', 'sku'])->groupBy('product_id');
        $values = $this->database->table('product_variants')
            ->join('product_variant_values', 'product_variant_values.product_variant_id', '=', 'product_variants.id')
            ->join('product_attribute_values', 'product_attribute_values.id', '=', 'product_variant_values.product_attribute_value_id')
            ->whereIn('product_variants.product_id', $ids)->where('product_variants.is_active', true)
            ->distinct()->get(['product_variants.product_id', 'product_attribute_values.value'])->groupBy('product_id');
        $categories = $this->categoryNames();
        $rows = [];

        foreach ($products as $product) {
            $words = $this->wordsOf(
                $product,
                array_values(array_map(strval(...), $codes->get($product->id, collect())->pluck('sku')->all())),
                array_values(array_map(strval(...), $values->get($product->id, collect())->pluck('value')->all())),
                $categories[(int) $product->category_id] ?? [],
            );

            foreach ($words as $word => $weight) {
                [, $latin, $sound] = $this->compared((string) $word);
                $rows[] = ['product_id' => $product->id, 'word' => (string) $word, 'latin' => $latin, 'sound' => $sound, 'weight' => $weight];
            }
        }

        $this->database->table('product_search_words')->whereIn('product_id', $ids)->delete();

        foreach (array_chunk($rows, 1000) as $some) {
            $this->database->table('product_search_words')->insert($some);
        }

        $now = CarbonImmutable::now();

        $this->database->table('product_search_documents')->upsert($products->map(fn (stdClass $product): array => [
            'product_id' => $product->id,
            // Changed this very second, it may change again within it: made once more then.
            'source_at' => ($at = CarbonImmutable::parse((string) $product->source_at))->greaterThan($now->subSeconds(2)) ? $at->subSecond() : $at,
            // Two makings are never at the same time by this clock: it says which words are read.
            'indexed_at' => $this->database->raw('clock_timestamp()'),
        ])->all(), ['product_id'], ['source_at', 'indexed_at']);

        return $products->count();
    }

    /**
     * Those in the trash too: which products a search may find is for the query
     * it narrows, and some lists still show them.
     *
     * @return Collection<int, stdClass>
     */
    protected function changed(): Collection
    {
        $latest = 'GREATEST(products.updated_at, brands.updated_at, categories.updated_at, variants.touched)';

        return $this->database->table('products')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoinSub(
                $this->database->table('product_variants')->select('product_id')->selectRaw('MAX(updated_at) AS touched')->groupBy('product_id'),
                'variants', 'variants.product_id', '=', 'products.id',
            )
            ->leftJoin('product_search_documents AS made', 'made.product_id', '=', 'products.id')
            ->whereRaw("(made.product_id IS NULL OR made.source_at < {$latest})")
            ->orderBy('products.id')
            ->limit(self::AT_ONCE)
            ->select(['products.id', 'products.name', 'products.sku', 'products.meta_keywords', 'products.category_id', 'brands.name AS brand'])
            ->selectRaw("COALESCE({$latest}, now()) AS source_at")
            ->get();
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $values
     * @param  list<string>  $categories  its own first, then the ones above it
     * @return array<int|string, int> a word of digits alone is a whole number here
     */
    protected function wordsOf(stdClass $product, array $codes, array $values, array $categories): array
    {
        $words = [];
        $add = function (string $word, int $weight) use (&$words): void {
            if ((mb_strlen($word) > 1 || ctype_digit($word)) && ($words[$word] ?? 0) < $weight) {
                $words[$word] = $weight;
            }
        };

        $name = SearchText::words((string) $product->name);

        foreach ($name as $at => $word) {
            $add($word, 10);

            // "Power Bank" is found by "powerbank" too.
            if (isset($name[$at + 1])) {
                $add(mb_substr($word.$name[$at + 1], 0, SearchText::MAX_LENGTH), 8);
            }
        }

        foreach ([(string) $product->sku, ...$codes] as $code) {
            $add(SearchText::joined($code), 10);
            array_map(fn (string $part) => $add($part, 9), SearchText::words($code));
        }

        array_map(fn (string $word) => $add($word, 6), [...SearchText::words((string) $product->brand), SearchText::joined((string) $product->brand)]);

        foreach ($categories as $above => $category) {
            array_map(fn (string $word) => $add($word, $above === 0 ? 4 : 3), SearchText::words($category));
        }

        foreach ([(string) $product->meta_keywords, ...$values] as $more) {
            array_map(fn (string $word) => $add($word, 3), SearchText::words($more));
        }

        arsort($words);

        return array_slice($words, 0, self::MOST_WORDS, true);
    }

    /** @return array<int, list<string>> */
    protected function categoryNames(): array
    {
        $all = $this->database->table('categories')->get(['id', 'name', 'parent_id'])->keyBy('id');
        $names = [];

        foreach ($all as $id => $category) {
            for ($at = $category, $seen = []; $at !== null && ! isset($seen[$at->id]); $at = $all->get($at->parent_id)) {
                $seen[$at->id] = true;
                $names[(int) $id][] = (string) $at->name;
            }
        }

        return $names;
    }
}
