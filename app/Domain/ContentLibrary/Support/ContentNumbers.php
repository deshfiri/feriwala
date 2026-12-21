<?php

namespace App\Domain\ContentLibrary\Support;

use App\Domain\ContentLibrary\Enums\ContentType;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Hands out serials (D92). One row for each product and type holds the last one
 * given; adding to it locks the row until the surrounding transaction ends, so
 * two people publishing at once are given numbers one after the other. A number
 * is never taken back, whatever happens to what it was given to.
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
