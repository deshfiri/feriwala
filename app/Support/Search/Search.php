<?php

namespace App\Support\Search;

use App\Domain\Account\Queries\PartnerSearch;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Search\ProductSearch;
use App\Domain\Supplier\Queries\VendorSearch;
use App\Support\Localization\MobileNumber;
use Closure;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One way every search box in Banij reads what was typed (Project Owner,
 * 2026-12-22: "all the search bars … exactly the same logic, easier and more
 * flexible").
 *
 * - **Any case, any spacing, Bangla or English digits.** `০১৭১২` is `01712`.
 * - **Words in any order, each found somewhere:** "karim 01712" finds Karim's
 *   row with that number; "panjabi navy" finds it whichever field says which.
 * - **Numbers and references however they are written:** `ORD-260126-ABCD`,
 *   `ord260126abcd` and `260126 abcd` are one reference ({@see self::code()}).
 * - **Mobile numbers in any form, or part of one:** `01712-345678`,
 *   `+880 1712 345678`, `1712345678`, `345678` ({@see self::phone()}).
 * - **A partner or vendor by anything they are known by**, their ID or just its
 *   last six digits ({@see self::partner()}, {@see self::vendor()}).
 * - `%` and `_` are only the letters typed, never wildcards.
 *
 *     Search::in($query, $typed, [
 *         Search::text('orders.customer->name'),
 *         Search::code('orders.reference'),
 *         Search::phone("orders.customer->>'mobile'"),
 *         Search::partner('orders.business_account_id'),
 *     ]);
 *
 * Nothing typed narrows nothing.
 */
final class Search
{
    /** Words looked at, at most: a pasted paragraph is not a search. */
    public const MOST_WORDS = 6;

    /** @var array<string, string> */
    private const BANGLA_DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /**
     * Narrow a query to what was typed.
     *
     * @param  list<Field>  $fields
     */
    public static function in(AnyBuilder $query, ?string $typed, array $fields): void
    {
        $typed = self::clean((string) $typed);

        if ($typed === '') {
            return;
        }

        $words = self::words($typed);

        $query->where(function (AnyBuilder $any) use ($typed, $words, $fields): void {
            // What only makes sense of the whole: a number, a reference, a partner.
            foreach ($fields as $field) {
                $field->whole($any, $typed);
            }

            // Or every word found, each in one of the fields.
            $any->orWhere(function (AnyBuilder $every) use ($words, $fields): void {
                foreach ($words as $word) {
                    $every->where(function (AnyBuilder $one) use ($word, $fields): void {
                        $one->whereRaw('false');

                        foreach ($fields as $field) {
                            $field->word($one, $word);
                        }
                    });
                }
            });
        });
    }

    /** What was typed, trimmed, spaces as one, Bangla digits as English ones. */
    public static function clean(string $typed): string
    {
        $typed = strtr(trim($typed), self::BANGLA_DIGITS);

        return mb_substr((string) preg_replace('/\s+/u', ' ', $typed), 0, 120);
    }

    /** @return list<string> */
    public static function words(string $typed): array
    {
        return array_slice(array_values(array_filter(explode(' ', self::clean($typed)), fn (string $word) => $word !== '')), 0, self::MOST_WORDS);
    }

    /** Only letters and digits, upper case: `ORD-260126-abcd` is `ORD260126ABCD`. */
    public static function compact(string $typed): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', self::clean($typed)));
    }

    /** `%` and `_` as themselves, inside a contains-pattern. */
    public static function contains(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }

    /**
     * Words found in the column, any case. JSON paths work as the query
     * builder writes them: `orders.customer->name`.
     */
    public static function text(string $column): Field
    {
        return new Field(
            word: fn (AnyBuilder $query, string $word) => $query->orWhere($column, 'ilike', self::contains($word)),
        );
    }

    /**
     * A reference, code or ID: found however it is spaced or dashed, in any
     * case, whole or in part. `$expression` is SQL, a column or `json->>'key'`.
     *
     * @param  literal-string  $expression
     */
    public static function code(string $expression): Field
    {
        $compacted = "regexp_replace(upper(coalesce(({$expression})::text, '')), '[^A-Z0-9]', '', 'g') LIKE ?";

        return new Field(
            word: function (AnyBuilder $query, string $word) use ($compacted): void {
                $compact = self::compact($word);

                if (strlen($compact) >= 2) {
                    $query->orWhereRaw($compacted, [self::contains($compact)]);
                }
            },
            whole: function (AnyBuilder $query, string $typed) use ($compacted): void {
                $compact = self::compact($typed);

                // Spaced out as several words: "ORD 260126 ABCD".
                if (str_contains($typed, ' ') && strlen($compact) >= 4) {
                    $query->orWhereRaw($compacted, [self::contains($compact)]);
                }
            },
        );
    }

    /**
     * A mobile or phone number, as people write it, or the part typed (four
     * digits at least). `$expression` is SQL, a column or `json->>'key'`.
     *
     * @param  literal-string  $expression
     */
    public static function phone(string $expression): Field
    {
        $digits = "regexp_replace(coalesce(({$expression})::text, ''), '[^0-9]', '', 'g')";

        return new Field(
            word: function (AnyBuilder $query, string $word) use ($digits): void {
                if (preg_match('/^\+?[0-9()\-.]{4,}$/', $word) === 1) {
                    $query->orWhereRaw("{$digits} LIKE ?", [self::contains(self::localDigits($word))]);
                }
            },
            whole: function (AnyBuilder $query, string $typed) use ($digits): void {
                if (preg_match('/^[0-9+\s\-().]+$/', $typed) !== 1) {
                    return;
                }

                $all = (string) preg_replace('/[^0-9]/', '', $typed);

                if (strlen($all) >= 4) {
                    $query->orWhereRaw("{$digits} LIKE ?", [self::contains(self::localDigits($all))]);
                }
            },
        );
    }

    /** A partner by anything they are known by ({@see PartnerSearch}), through the column holding their id. */
    public static function partner(string $column): Field
    {
        return new Field(whole: function (AnyBuilder $query, string $typed) use ($column): void {
            $ids = app(PartnerSearch::class)->ids($typed);

            if ($ids !== null) {
                $query->orWhereIn($column, $ids);
            }
        });
    }

    /** A vendor by anything they are known by ({@see VendorSearch}), through the column holding their id. */
    public static function vendor(string $column): Field
    {
        return new Field(whole: function (AnyBuilder $query, string $typed) use ($column): void {
            $ids = app(VendorSearch::class)->ids($typed);

            if ($ids !== null) {
                $query->orWhereIn($column, $ids);
            }
        });
    }

    /**
     * A product, found the way the catalogue finds one (D98): its name in
     * Bangla or English, misspelt, its BPC, brand or category. Through the
     * column holding the product's id.
     */
    public static function product(string $column): Field
    {
        return new Field(whole: function (AnyBuilder $query, string $typed) use ($column): void {
            $found = app(ProductSearch::class)->for($typed)->found(Product::withTrashed());

            if ($found !== null) {
                $query->orWhereIn($column, $found);
            }
        });
    }

    /**
     * Found by a row this one points at, by that row's own fields: a shipment
     * by its order's number, a payable by its product's name. `$rows` selects
     * the one column `$column` holds.
     *
     *     Search::related('shipments.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')])
     *
     * @param  Builder<covariant Model>  $rows
     * @param  list<Field>  $fields
     */
    public static function related(string $column, Builder $rows, array $fields): Field
    {
        $matching = fn (Closure $look): Closure => function (AnyBuilder $query, string $typed) use ($column, $rows, $fields, $look): void {
            $query->orWhereIn($column, (clone $rows)->where(function (AnyBuilder $any) use ($typed, $fields, $look): void {
                $any->whereRaw('false');

                foreach ($fields as $field) {
                    $look($field, $any, $typed);
                }
            }));
        };

        return new Field(
            word: $matching(fn (Field $field, AnyBuilder $any, string $word) => $field->word($any, $word)),
            whole: $matching(fn (Field $field, AnyBuilder $any, string $typed) => $field->whole($any, $typed)),
        );
    }

    /**
     * Anything else, written by the caller: called for each word, and once for
     * the whole of what was typed. Each must add `or…` conditions only.
     *
     * @param  (Closure(AnyBuilder, string): mixed)|null  $word
     * @param  (Closure(AnyBuilder, string): mixed)|null  $whole
     */
    public static function custom(?Closure $word = null, ?Closure $whole = null): Field
    {
        return new Field(word: $word, whole: $whole);
    }

    /**
     * The national part of a Bangladeshi number, so `+8801712…`, `8801712…`
     * and `01712…` all find a number stored any of those ways.
     */
    private static function localDigits(string $typed): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $typed);

        if (str_starts_with($digits, '880') && strlen($digits) > 10) {
            return substr($digits, 3);
        }

        return str_starts_with($digits, '0') && strlen($digits) === 11 ? substr($digits, 1) : $digits;
    }

    /** The E.164 form, when what was typed is a whole mobile number. */
    public static function mobile(string $typed): ?string
    {
        return app(MobileNumber::class)->normalise(self::clean($typed));
    }
}
