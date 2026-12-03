<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * District → Area, the address format customers choose from, and the delivery
 * zone each place is in (D46).
 *
 *   - `address_districts`: the 64 districts of `bd_locations` with the name
 *     they are shown by and the zone their areas follow;
 *   - `address_areas`: the areas of each district. `area_key` is the id the
 *     outside world keeps (`area:26:savar`) and never changes, even when staff
 *     rename the area or move it to another district. A null `zone` follows
 *     the district's. `upazila_id` is the old address list's place that means
 *     the same area, so an address saved before still reaches the same zone.
 *
 * Orders gain the third zone and `delivery_breakdown`, how the charge was made
 * up, frozen with the rest of the delivery snapshot (D37). The shared address
 * book may now name an area instead of an upazila.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('address_districts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('district_id')->unique()->constrained('bd_locations')->restrictOnDelete();
            $table->string('name_en', 120);
            $table->string('name_bn', 120)->nullable();
            $table->jsonb('aliases')->default('[]');
            $table->string('zone', 16);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('address_areas', function (Blueprint $table): void {
            $table->id();
            $table->string('area_key', 80)->unique();
            $table->foreignId('district_id')->constrained('bd_locations')->restrictOnDelete();
            $table->string('name_en', 120);
            $table->string('name_bn', 120)->nullable();
            $table->jsonb('aliases')->default('[]');
            $table->string('zone', 16)->nullable();
            $table->foreignId('upazila_id')->nullable()->constrained('bd_locations')->restrictOnDelete();
            $table->foreignId('suggested_district_id')->nullable()->constrained('bd_locations')->restrictOnDelete();
            $table->jsonb('similar_to')->default('[]');
            $table->boolean('zone_check')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['district_id', 'is_active']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE address_districts
                ADD CONSTRAINT address_districts_zone_known CHECK (zone IN ('inside_dhaka', 'sub_dhaka', 'outside_dhaka'));

            ALTER TABLE address_areas
                ADD CONSTRAINT address_areas_zone_known CHECK (zone IS NULL OR zone IN ('inside_dhaka', 'sub_dhaka', 'outside_dhaka'));

            CREATE UNIQUE INDEX address_areas_name_once_per_district ON address_areas (district_id, lower(name_en));
            CREATE UNIQUE INDEX address_areas_upazila_once ON address_areas (upazila_id) WHERE upazila_id IS NOT NULL;

            CREATE TRIGGER address_areas_locked_columns
                BEFORE UPDATE OF area_key ON address_areas
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('area_key');

            ALTER TABLE orders ADD COLUMN delivery_breakdown jsonb;

            ALTER TABLE orders
                DROP CONSTRAINT orders_delivery_area_known,
                ADD CONSTRAINT orders_delivery_area_known CHECK (
                    delivery_area IS NULL OR delivery_area IN ('inside_dhaka', 'sub_dhaka', 'outside_dhaka')
                );

            CREATE TRIGGER orders_delivery_breakdown_locked
                BEFORE UPDATE OF delivery_breakdown ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('delivery_breakdown');

            ALTER TABLE shared_addresses
                ADD COLUMN area_id bigint REFERENCES address_areas (id) ON DELETE RESTRICT,
                ALTER COLUMN upazila_id DROP NOT NULL,
                ADD CONSTRAINT shared_addresses_place_named CHECK (upazila_id IS NOT NULL OR area_id IS NOT NULL),
                ADD CONSTRAINT shared_addresses_union_needs_upazila CHECK (union_id IS NULL OR upazila_id IS NOT NULL);
        SQL);

        $this->hierarchyFunction(upazilaOptional: true);

        // Sub-Dhaka starts at the Inside Dhaka charge in force, so an address
        // that moves to the new zone costs the same until staff price it.
        DB::statement(<<<'SQL'
            INSERT INTO fee_rules (public_id, fee_type, package_id, amount, currency_code, effective_from, is_active, note, created_at, updated_at)
            SELECT ?, 'customer_delivery_sub_dhaka', NULL, amount, currency_code, now(), true, 'Started at the Inside Dhaka charge.', now(), now()
            FROM fee_rules
            WHERE fee_type = 'customer_delivery_inside_dhaka' AND package_id IS NULL AND is_active
              AND effective_from <= now() AND (effective_until IS NULL OR effective_until > now())
            ORDER BY effective_from DESC, id DESC
            LIMIT 1
        SQL, [(string) strtolower(Str::ulid())]);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS orders_delivery_breakdown_locked ON orders;
            ALTER TABLE orders DROP COLUMN IF EXISTS delivery_breakdown;
            DROP TRIGGER IF EXISTS address_areas_locked_columns ON address_areas;
            ALTER TABLE shared_addresses
                DROP CONSTRAINT IF EXISTS shared_addresses_place_named,
                DROP CONSTRAINT IF EXISTS shared_addresses_union_needs_upazila,
                DROP COLUMN IF EXISTS area_id;
        SQL);

        $this->hierarchyFunction(upazilaOptional: false);

        Schema::dropIfExists('address_areas');
        Schema::dropIfExists('address_districts');
    }

    /** The shared address book's nesting check, with an upazila that may be left out when an area is named. */
    private function hierarchyFunction(bool $upazilaOptional): void
    {
        $guard = $upazilaOptional ? 'IF NEW.upazila_id IS NOT NULL THEN' : 'IF true THEN';
        $areaCheck = $upazilaOptional ? <<<'SQL'
                IF NEW.area_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.area_id IS DISTINCT FROM OLD.area_id)
                    AND NOT EXISTS (SELECT 1 FROM address_areas WHERE id = NEW.area_id AND district_id = NEW.district_id) THEN
                    RAISE EXCEPTION 'shared_addresses.area_id % is not an area of district %', NEW.area_id, NEW.district_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
        SQL : '';

        $columns = $upazilaOptional ? 'division_id, district_id, upazila_id, union_id, area_id' : 'division_id, district_id, upazila_id, union_id';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION feriwala_shared_address_location_hierarchy_is_valid() RETURNS trigger AS \$\$
            DECLARE
                division_type text;
                district_type text;
                district_parent bigint;
                upazila_type text;
                upazila_parent bigint;
                union_type text;
                union_parent bigint;
            BEGIN
                SELECT type INTO division_type FROM bd_locations WHERE id = NEW.division_id;
                IF division_type IS DISTINCT FROM 'division' THEN
                    RAISE EXCEPTION 'shared_addresses.division_id % is not a division', NEW.division_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                SELECT type, parent_id INTO district_type, district_parent FROM bd_locations WHERE id = NEW.district_id;
                IF district_type IS DISTINCT FROM 'district' OR district_parent IS DISTINCT FROM NEW.division_id THEN
                    RAISE EXCEPTION 'shared_addresses.district_id % is not a district of division %', NEW.district_id, NEW.division_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                {$guard}
                    SELECT type, parent_id INTO upazila_type, upazila_parent FROM bd_locations WHERE id = NEW.upazila_id;
                    IF upazila_type IS DISTINCT FROM 'upazila' OR upazila_parent IS DISTINCT FROM NEW.district_id THEN
                        RAISE EXCEPTION 'shared_addresses.upazila_id % is not an upazila of district %', NEW.upazila_id, NEW.district_id
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF NEW.union_id IS NOT NULL THEN
                    SELECT type, parent_id INTO union_type, union_parent FROM bd_locations WHERE id = NEW.union_id;
                    IF union_type IS DISTINCT FROM 'union' OR union_parent IS DISTINCT FROM NEW.upazila_id THEN
                        RAISE EXCEPTION 'shared_addresses.union_id % is not a union of upazila %', NEW.union_id, NEW.upazila_id
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                {$areaCheck}

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS shared_addresses_location_hierarchy_is_valid ON shared_addresses;
            CREATE TRIGGER shared_addresses_location_hierarchy_is_valid
                BEFORE INSERT OR UPDATE OF {$columns} ON shared_addresses
                FOR EACH ROW EXECUTE FUNCTION feriwala_shared_address_location_hierarchy_is_valid();
        SQL);
    }
};
