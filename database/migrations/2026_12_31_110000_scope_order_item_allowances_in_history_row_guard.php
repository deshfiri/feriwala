<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `feriwala_history_row_guard()` guards both `order_items` and `stock_movements`.
 * Its two `order_items`-only allowances read `NEW.order_id`, and PL/pgSQL resolves
 * that field even when the table-name test beside it is false, so every guarded
 * change to a stock movement failed with "record new has no field order_id" —
 * including the foreign key's own SET NULL when a product is permanently deleted.
 * The rule is unchanged; those allowances only move inside a branch of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared($this->function(<<<'SQL'

    DECLARE
        spec text;
        col text;
        key text;
        permitted boolean;
        old_json jsonb := to_jsonb(OLD);
        new_json jsonb := to_jsonb(NEW);
    BEGIN
        FOR key IN SELECT jsonb_object_keys(new_json) LOOP
            IF (old_json -> key) IS NOT DISTINCT FROM (new_json -> key) THEN
                CONTINUE;
            END IF;

            permitted := false;

                -- Only order_items has these columns. Kept in a branch of its own so
                -- NEW.order_id is never read for another table (a stock movement).
                IF TG_TABLE_NAME = 'order_items' THEN
                    -- An exchange line gets its stock hold once the returned goods are approved.
                    IF key = 'stock_reservation_id'
                        AND jsonb_typeof(old_json -> key) = 'null'
                        AND jsonb_typeof(new_json -> key) <> 'null'
                        AND EXISTS (SELECT 1 FROM orders WHERE id = NEW.order_id AND source = 'exchange') THEN
                        permitted := true;
                    END IF;
            
                    -- A line an applied revision of its own order replaced or removed (D38).
                    IF key = 'superseded_by_revision_id'
                        AND jsonb_typeof(old_json -> key) = 'null'
                        AND jsonb_typeof(new_json -> key) <> 'null'
                        AND EXISTS (
                            SELECT 1
                            FROM order_revisions r
                            JOIN order_revision_lines l ON l.order_revision_id = r.id
                            WHERE r.id = NEW.superseded_by_revision_id
                                AND r.order_id = NEW.order_id
                                AND r.status = 'applied'
                                AND l.previous_order_item_id = NEW.id
                        ) THEN
                        permitted := true;
                    END IF;
                END IF;

            FOREACH spec IN ARRAY TG_ARGV LOOP
                col := split_part(spec, ':', 1);

                -- Filling an empty snapshot with what the product says now.
                IF key = col || '_snapshot'
                    AND jsonb_typeof(old_json -> key) = 'null'
                    AND (new_json -> key) IS NOT DISTINCT FROM feriwala_snapshot_of(split_part(spec, ':', 2), (new_json ->> col)::bigint) THEN
                    permitted := true;
                END IF;

                -- The foreign key's own SET NULL, once the snapshot is in place.
                IF key = col
                    AND pg_trigger_depth() > 1
                    AND jsonb_typeof(old_json -> key) <> 'null'
                    AND jsonb_typeof(new_json -> key) = 'null'
                    AND jsonb_typeof(new_json -> (col || '_snapshot')) = 'object' THEN
                    permitted := true;
                END IF;
            END LOOP;

            IF NOT permitted THEN
                RAISE EXCEPTION '% is a snapshot of what happened: changing % is not permitted.', TG_TABLE_NAME, key
                    USING ERRCODE = 'restrict_violation';
            END IF;
        END LOOP;

        RETURN NEW;
    END;
    
SQL));
    }

    public function down(): void
    {
        DB::unprepared($this->function(<<<'SQL'

    DECLARE
        spec text;
        col text;
        key text;
        permitted boolean;
        old_json jsonb := to_jsonb(OLD);
        new_json jsonb := to_jsonb(NEW);
    BEGIN
        FOR key IN SELECT jsonb_object_keys(new_json) LOOP
            IF (old_json -> key) IS NOT DISTINCT FROM (new_json -> key) THEN
                CONTINUE;
            END IF;

            permitted := false;

                -- An exchange line gets its stock hold once the returned goods are approved.
                IF TG_TABLE_NAME = 'order_items'
                    AND key = 'stock_reservation_id'
                    AND jsonb_typeof(old_json -> key) = 'null'
                    AND jsonb_typeof(new_json -> key) <> 'null'
                    AND EXISTS (SELECT 1 FROM orders WHERE id = NEW.order_id AND source = 'exchange') THEN
                    permitted := true;
                END IF;
            
                -- A line an applied revision of its own order replaced or removed (D38).
                IF TG_TABLE_NAME = 'order_items'
                    AND key = 'superseded_by_revision_id'
                    AND jsonb_typeof(old_json -> key) = 'null'
                    AND jsonb_typeof(new_json -> key) <> 'null'
                    AND EXISTS (
                        SELECT 1
                        FROM order_revisions r
                        JOIN order_revision_lines l ON l.order_revision_id = r.id
                        WHERE r.id = NEW.superseded_by_revision_id
                            AND r.order_id = NEW.order_id
                            AND r.status = 'applied'
                            AND l.previous_order_item_id = NEW.id
                    ) THEN
                    permitted := true;
                END IF;

            FOREACH spec IN ARRAY TG_ARGV LOOP
                col := split_part(spec, ':', 1);

                -- Filling an empty snapshot with what the product says now.
                IF key = col || '_snapshot'
                    AND jsonb_typeof(old_json -> key) = 'null'
                    AND (new_json -> key) IS NOT DISTINCT FROM feriwala_snapshot_of(split_part(spec, ':', 2), (new_json ->> col)::bigint) THEN
                    permitted := true;
                END IF;

                -- The foreign key's own SET NULL, once the snapshot is in place.
                IF key = col
                    AND pg_trigger_depth() > 1
                    AND jsonb_typeof(old_json -> key) <> 'null'
                    AND jsonb_typeof(new_json -> key) = 'null'
                    AND jsonb_typeof(new_json -> (col || '_snapshot')) = 'object' THEN
                    permitted := true;
                END IF;
            END LOOP;

            IF NOT permitted THEN
                RAISE EXCEPTION '% is a snapshot of what happened: changing % is not permitted.', TG_TABLE_NAME, key
                    USING ERRCODE = 'restrict_violation';
            END IF;
        END LOOP;

        RETURN NEW;
    END;
    
SQL));
    }

    /**
     * @param  literal-string  $body
     * @return literal-string
     */
    private function function(string $body): string
    {
        return 'CREATE OR REPLACE FUNCTION feriwala_history_row_guard() RETURNS trigger LANGUAGE plpgsql AS $guard$'.$body.'$guard$;';
    }
};
