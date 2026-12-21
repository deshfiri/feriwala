<?php

namespace App\Domain\Catalog\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Finding products by what somebody typed (D98), the one search of every
 * storefront, panel and app.
 *
 * Each word typed is matched with the words products have: the same word or the
 * start of it, a word staff say means the same, and a part of a longer one. Only
 * when there is none of those is it taken as misspelt, and matched by its sound
 * and by a letter or two. A product is found by as many of the words as any
 * product has, whatever order they came in ({@see ProductMatches}).
 */
class ProductSearch
{
    private const SAME = 100;

    private const STARTS = 90;

    private const MEANS = 85;

    private const PART = 60;

    private const SOUNDS = 55;

    private const NEARLY = 45;

    /** Words one typed word may stand for: "s" starts half the catalogue. */
    private const MOST_PER_WORD = 300;

    public function __construct(protected ProductSearchIndex $index) {}

    /**
     * Narrow a query to what was typed, the best matches first. Nothing typed
     * narrows nothing.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function apply(Builder $query, string $typed, string $column = 'products.id', bool $bestFirst = true): Builder
    {
        if (trim($typed) === '') {
            return $query;
        }

        $matches = $this->for($typed);
        $matches->narrow($query, $column);

        return $bestFirst ? $matches->rank($query, $column) : $query;
    }

    public function for(string $typed): ProductMatches
    {
        $this->index->refresh();

        $vocabulary = $this->index->vocabulary();
        $groups = $this->index->groups();
        $words = $this->asSaid(SearchText::typed($this->asCodes($typed, $vocabulary)), $groups, $vocabulary);

        return new ProductMatches(array_map(function (string $word) use ($vocabulary, $groups): array {
            $latin = SearchText::latin($word);
            $sound = SearchText::sound($latin);
            $found = $this->written($latin, $word, $vocabulary, asTyped: true);

            foreach ($this->meanings($word, $latin, $sound, $groups) as $other) {
                foreach ($this->written($other[1], $other[0], $vocabulary, asTyped: false) as $match => $score) {
                    $found[$match] = max($found[$match] ?? 0, min($score, self::MEANS));
                }
            }

            if ($found === []) {
                $found = $this->misspelt($latin, $sound, $vocabulary);
            }

            arsort($found);

            return array_slice($found, 0, self::MOST_PER_WORD, true);
        }, $words), $words === [] ? trim($typed) : '');
    }

    /**
     * A code typed in one piece is one word where a product's has it: "pc-pan"
     * out of BPC-PANTS, "ket-red-9" out of a variation's code.
     *
     * @param  list<array{string, string, string}>  $vocabulary
     */
    protected function asCodes(string $typed, array $vocabulary): string
    {
        return (string) preg_replace_callback('/[\p{L}\p{N}]+(?:[-\/._][\p{L}\p{N}]+)+/u', function (array $code) use ($vocabulary): string {
            $joined = SearchText::latin(SearchText::joined($code[0]));

            if (strlen($joined) < 4) {
                return $code[0];
            }

            foreach ($vocabulary as [, $said]) {
                if (str_contains($said, $joined)) {
                    return $joined;
                }
            }

            return $code[0];
        }, $typed);
    }

    /**
     * Two words that are one together are that one: "hat ghori" by staff's words,
     * "T shirt" and "750 ml" by a product's. A letter left over says nothing.
     *
     * @param  list<string>  $words
     * @param  list<list<array{string, string, string}>>  $groups
     * @param  list<array{string, string, string}>  $vocabulary
     * @return list<string>
     */
    protected function asSaid(array $words, array $groups, array $vocabulary): array
    {
        $kept = array_flip(array_column(array_merge(...$groups), 1));
        $written = array_flip(array_column($vocabulary, 1));
        $said = [];

        for ($at = 0; $at < count($words); $at++) {
            $word = $words[$at];
            $letter = mb_strlen($word) === 1 && ! ctype_digit($word);

            if (isset($words[$at + 1])) {
                $both = SearchText::latin($word.$words[$at + 1]);

                $size = ctype_digit($word) && mb_strlen($words[$at + 1]) <= 3;

                if (isset($kept[$both]) || (($letter || $size || mb_strlen($words[$at + 1]) === 1) && isset($written[$both]))) {
                    $said[] = $word.$words[++$at];

                    continue;
                }
            }

            if (! $letter || count($words) === 1) {
                $said[] = $word;
            }
        }

        return $said;
    }

    /**
     * Words of products written like this one. As typed, it may be only the start
     * of one; one of staff's words is whole, and only a part of a longer word.
     *
     * @param  list<array{string, string, string}>  $vocabulary
     * @return array<int|string, int>
     */
    protected function written(string $latin, string $word, array $vocabulary, bool $asTyped): array
    {
        $found = [];
        $long = strlen($latin);

        foreach ($vocabulary as [$one, $said]) {
            $score = match (true) {
                $one === $word, $said === $latin => self::SAME,
                $asTyped && str_starts_with($said, $latin) => self::STARTS,
                $long >= ($asTyped && ! ctype_digit($latin) ? 3 : 4) && str_contains($said, $latin) => self::PART,
                default => 0,
            };

            if ($score > 0) {
                $found[$one] = $score;
            }
        }

        return $found;
    }

    /**
     * @param  list<list<array{string, string, string}>>  $groups
     * @return list<array{string, string, string}>
     */
    protected function meanings(string $word, string $latin, string $sound, array $groups): array
    {
        $others = [];

        foreach ($groups as $group) {
            foreach ($group as [$one, $said, $sounds]) {
                if ($one === $word || $said === $latin
                    || (strlen($latin) >= 3 && str_starts_with($said, $latin))
                    || ($this->telling($latin, $sound) && $sounds === $sound)
                    || (strlen($latin) >= 5 && SearchText::apart($latin, $said) === 1)) {
                    array_push($others, ...$group);

                    break;
                }
            }
        }

        return $others;
    }

    /**
     * @param  list<array{string, string, string}>  $vocabulary
     * @return array<int|string, int>
     */
    protected function misspelt(string $latin, string $sound, array $vocabulary): array
    {
        $long = strlen($latin);

        // A size or a code is not misspelt into another one.
        if ($long < 3 || $long > SearchText::MAX_LENGTH || preg_match('/[0-9]/', $latin) === 1) {
            return [];
        }

        $sounds = [];
        $nearly = [];
        $nearest = $long >= 7 ? 2 : ($long >= 4 ? 1 : 0);

        foreach ($vocabulary as [$one, $said, $its]) {
            if ($this->telling($latin, $sound) && $its === $sound) {
                $sounds[$one] = self::SOUNDS;
            }

            if ($nearest > 0 && abs(strlen($said) - $long) <= $nearest && ($said[0] ?? '') === $latin[0]) {
                $apart = SearchText::apart($latin, $said);

                if ($apart <= $nearest) {
                    $nearly = $apart < $nearest ? [] : $nearly;
                    $nearest = $apart;
                    $nearly[$one] = self::NEARLY;
                }
            }
        }

        return $sounds + $nearly;
    }

    /** A sound too short to go by would match words that only share a letter or two. */
    protected function telling(string $latin, string $sound): bool
    {
        return strlen($sound) >= 3 || (strlen($sound) === 2 && strlen($latin) >= 4);
    }
}
