<?php

namespace App\Support\Search;

use Closure;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;

/**
 * One place a search looks ({@see Search}): what it does with each word typed,
 * and with the whole of it. Each adds `or…` conditions only.
 */
final class Field
{
    /**
     * @param  (Closure(AnyBuilder, string): mixed)|null  $word
     * @param  (Closure(AnyBuilder, string): mixed)|null  $whole
     */
    public function __construct(
        private readonly ?Closure $word = null,
        private readonly ?Closure $whole = null,
    ) {}

    public function word(AnyBuilder $query, string $word): void
    {
        if ($this->word !== null) {
            ($this->word)($query, $word);
        }
    }

    public function whole(AnyBuilder $query, string $typed): void
    {
        if ($this->whole !== null) {
            ($this->whole)($query, $typed);
        }
    }
}
