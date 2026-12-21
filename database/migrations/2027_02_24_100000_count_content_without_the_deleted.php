<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Content is counted by what is there (D92, amended 2026-12-22): 01, 02, 03, and
 * what is deleted leaves no gap. A number is one item's among those that are
 * there; a deleted item keeps, as its record, the one it had.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE content_items DROP CONSTRAINT content_items_product_id_type_serial_unique;

            CREATE UNIQUE INDEX content_items_one_number ON content_items (product_id, type, serial) WHERE deleted_at IS NULL;

            -- Out of the way first: no two may have one number, not even for a moment.
            UPDATE content_items SET serial = serial + 1000000 WHERE serial IS NOT NULL AND deleted_at IS NULL;

            UPDATE content_items i SET serial = counted.place
            FROM (
                SELECT id, row_number() OVER (PARTITION BY product_id, type ORDER BY serial) AS place
                FROM content_items WHERE serial IS NOT NULL AND deleted_at IS NULL
            ) counted
            WHERE counted.id = i.id;

            UPDATE content_sequences s SET last_serial = (
                SELECT count(*) FROM content_items i
                WHERE i.product_id = s.product_id AND i.type = s.type AND i.serial IS NOT NULL AND i.deleted_at IS NULL
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE content_items i SET serial = 1000000 + counted.place
            FROM (
                SELECT id, row_number() OVER (PARTITION BY product_id, type ORDER BY id) AS place
                FROM content_items WHERE serial IS NOT NULL AND deleted_at IS NOT NULL
            ) counted
            WHERE counted.id = i.id;

            DROP INDEX content_items_one_number;

            ALTER TABLE content_items ADD CONSTRAINT content_items_product_id_type_serial_unique UNIQUE (product_id, type, serial);
        SQL);
    }
};
