<?php

use App\Domain\Location\Actions\ImportAddressAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every area gets the postcode it suggests, and the other postcodes it may
 * have; every district gets its division. They come from the address list the
 * Project Owner gave on 2026-12-05 (`database/data/address-areas/bd_addresses.json`),
 * and are filled into what is already there. The 16 areas that list adds are
 * added. No area id (`area_key`) changes, so every address and order saved
 * before still names the same area.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('address_areas', function (Blueprint $table): void {
            $table->char('postal_code', 4)->nullable();
            $table->jsonb('postal_code_candidates')->default('[]');
            // A place listed twice: the area it was merged into.
            $table->foreignId('merged_into_id')->nullable()->constrained('address_areas')->restrictOnDelete();
        });

        Schema::table('address_districts', function (Blueprint $table): void {
            $table->string('division_en', 60)->nullable();
        });

        // A person's own address (billing, checkout) names its area too; the
        // division and country code come from it. Older rows keep working.
        Schema::table('user_addresses', function (Blueprint $table): void {
            $table->string('area_id', 80)->nullable();
            $table->string('division', 60)->nullable();
            $table->char('country_code', 2)->nullable();
        });

        DB::statement("ALTER TABLE address_areas ADD CONSTRAINT address_areas_postal_code_digits CHECK (postal_code IS NULL OR postal_code ~ '^[0-9]{4}$')");

        if (DB::table('bd_locations')->where('type', 'district')->exists()) {
            app(ImportAddressAreas::class)->handle();
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE address_areas DROP CONSTRAINT IF EXISTS address_areas_postal_code_digits');

        Schema::table('address_areas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('merged_into_id');
            $table->dropColumn(['postal_code', 'postal_code_candidates']);
        });

        Schema::table('address_districts', function (Blueprint $table): void {
            $table->dropColumn('division_en');
        });

        Schema::table('user_addresses', function (Blueprint $table): void {
            $table->dropColumn(['area_id', 'division', 'country_code']);
        });
    }
};
