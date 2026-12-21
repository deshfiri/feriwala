<?php

namespace App\Domain\Catalog\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What one search came to: for each word typed, the words of products it stands
 * for and how surely ({@see ProductSearch}).
 *
 * It narrows a query that already says which products its reader may see, and
 * never widens one.
 */
final class ProductMatches
{
    /**
     * @param  list<array<int|string, int>>  $words  a word of digits alone is a whole number here
     * @param  string  $signs  what was typed, when there is no word in it: "%"
     */
    public function __construct(private readonly array $words, private readonly string $signs = '') {}

    /**
     * Keep the products having the most of the words, and more than half of them:
     * "red cotton shirt" finds cotton shirts where there is no red one, while
     * two words, or the two parts of a code, are both meant.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function narrow(Builder $query, string $column = 'products.id'): Builder
    {
        $ids = $this->found($query, $column);

        return $ids === null ? $query->whereRaw('FALSE') : $query->whereIn($column, $ids);
    }

    /**
     * The products {@see narrow()} keeps, or null for none, for a query that has
     * another way of being found beside this one.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $within
     */
    public function found(Builder $within, string $column = 'products.id'): ?QueryBuilder
    {
        if ($this->signs !== '') {
            return DB::table('products')->where('name', 'ilike', '%'.addcslashes($this->signs, '%_\\').'%')->select('id');
        }

        if (array_filter($this->words) === []) {
            return null;
        }

        $most = (int) DB::query()->fromSub($this->points(), 'search')
            ->whereIn('search.search_product_id', (clone $within)->toBase()->reorder()->select($column))
            ->max('search.search_words');

        if ($most * 2 <= count($this->words)) {
            return null;
        }

        return DB::query()->fromSub($this->points(), 'search')->where('search.search_words', $most)->select('search.search_product_id');
    }

    /**
     * The best matches first, before whatever order the query has next.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function rank(Builder $query, string $column = 'products.id'): Builder
    {
        return $this->score($query, $column)->orderByRaw('COALESCE(search_score.search_points, 0) DESC');
    }

    /**
     * How well each product matches, as `search_score.search_points` beside it.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function score(Builder $query, string $column = 'products.id'): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable().'.*');
        }

        return $query->leftJoinSub($this->points(), 'search_score', 'search_score.search_product_id', '=', $column);
    }

    private function points(): QueryBuilder
    {
        $values = [];
        $bindings = [];

        foreach ($this->words as $place => $found) {
            foreach ($found as $word => $score) {
                $values[] = '(?::int, ?::text, ?::int)';
                array_push($bindings, $place, (string) $word, $score);
            }
        }

        if ($values === []) {
            $values[] = '(0, NULL::text, 0)';
        }

        // Each word typed counts once for a product, at its best.
        $each = DB::query()->fromRaw('(VALUES '.implode(', ', $values).') AS typed(place, word, score)', $bindings)
            ->join('product_search_words', 'product_search_words.word', '=', 'typed.word')
            ->groupBy('product_search_words.product_id', 'typed.place')
            ->select('product_search_words.product_id')
            ->selectRaw('MAX(typed.score * product_search_words.weight) AS best');

        return DB::query()->fromSub($each, 'each_word')->groupBy('product_id')
            ->select('product_id AS search_product_id')
            ->selectRaw('COUNT(*) AS search_words, SUM(best)::int AS search_points');
    }
}
