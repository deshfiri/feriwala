<?php

namespace App\Domain\ContentLibrary\Support;

use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentRelease;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Hands out serials (D92). One row for each product and type holds the last one
 * given; adding to it locks the row until the surrounding transaction ends, so
 * two people publishing at once are given numbers one after the other.
 *
 * They count what is there: when something is deleted, or becomes another type,
 * those after it move up and the next one goes on from the last.
 */
class ContentNumbers
{
    /**
     * The next `$count` serials of a type for a product, in order.
     *
     * @return list<int>
     */
    public function next(int $productId, ContentType $type, int $count = 1): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Serials are only given inside the transaction that uses them.');
        }

        $last = (int) DB::selectOne(<<<'SQL'
            INSERT INTO content_sequences (product_id, type, last_serial) VALUES (?, ?, ?)
            ON CONFLICT (product_id, type) DO UPDATE SET last_serial = content_sequences.last_serial + EXCLUDED.last_serial
            RETURNING last_serial
        SQL, [$productId, $type->value, $count])->last_serial;

        return range($last - $count + 1, $last);
    }

    /**
     * Keeps a product's content to this transaction: everything that renumbers
     * takes this first, so two of them never wait for each other.
     *
     * @param  list<int>  $productIds
     */
    public function hold(array $productIds): void
    {
        ContentRelease::withTrashed()->whereIn('product_id', $productIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Counts these types of a product again, 01 to the last, in the order they
     * have. Wants the product held ({@see hold()}).
     *
     * @param  list<string>  $types
     */
    public function close(int $productId, array $types): void
    {
        $types = array_values(array_unique($types));
        // By type name, as publishing takes them.
        sort($types);

        foreach ($types as $type) {
            DB::table('content_sequences')->where('product_id', $productId)->where('type', $type)->lockForUpdate()->first();
        }

        foreach ($types as $type) {
            $numbered = fn () => DB::table('content_items')->where('product_id', $productId)->where('type', $type)->whereNotNull('serial')->whereNull('deleted_at');

            // Out of the way first: no two may have one number, not even for a moment.
            $numbered()->update(['serial' => DB::raw('serial + 1000000')]);
            DB::update(<<<'SQL'
                UPDATE content_items i SET serial = counted.place
                FROM (
                    SELECT id, row_number() OVER (ORDER BY serial) AS place FROM content_items
                    WHERE product_id = ? AND type = ? AND serial IS NOT NULL AND deleted_at IS NULL
                ) counted
                WHERE counted.id = i.id
            SQL, [$productId, $type]);

            DB::table('content_sequences')->where('product_id', $productId)->where('type', $type)->update(['last_serial' => $numbered()->count()]);
        }
    }

    /**
     * The last serial given for each type, for names shown before publishing.
     *
     * @return array<string, int>
     */
    public function last(int $productId): array
    {
        return DB::table('content_sequences')
            ->where('product_id', $productId)
            ->pluck('last_serial', 'type')
            ->map(fn ($serial) => (int) $serial)
            ->all();
    }
}
