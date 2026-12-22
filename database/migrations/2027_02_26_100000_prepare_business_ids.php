<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Business IDs (D102): `BNJ-P-MMYY-000001` for partners, `BNJ-V-MMYY-000001` for
 * vendors. This prepares for them and changes no account's ID: that is
 * `php artisan business-ids --apply`, after a dry run and a backup.
 *
 * - `partner_number` grows to hold the new, longer ID.
 * - `business_id_sequences`: the last serial given, for partners and for
 *   vendors. Without a row a kind keeps its old numbering, so nothing changes
 *   until the replacement; a database with no accounts of a kind yet (a new
 *   install) starts on business IDs straight away.
 * - `business_id_history`: each replaced ID and the one that took its place,
 *   private, never shown, only added to: an old ID still finds its account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_accounts', function (Blueprint $table): void {
            $table->string('partner_number', 24)->nullable()->change();
        });

        Schema::create('business_id_sequences', function (Blueprint $table): void {
            $table->string('kind', 10)->primary();
            $table->unsignedBigInteger('last_serial')->default(0);
            $table->timestamps();
        });

        Schema::create('business_id_history', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10);
            $table->unsignedBigInteger('owner_id');
            $table->string('old_id', 32)->nullable();
            $table->string('new_id', 24);
            $table->timestamp('replaced_at');

            $table->unique(['kind', 'old_id']);
            $table->unique(['kind', 'new_id']);
            $table->index(['kind', 'owner_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER business_id_history_no_update
                BEFORE UPDATE ON business_id_history
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            CREATE TRIGGER business_id_history_no_delete
                BEFORE DELETE ON business_id_history
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
        SQL);

        foreach (['partner' => 'business_accounts', 'vendor' => 'suppliers'] as $kind => $table) {
            if (! DB::table($table)->exists()) {
                DB::table('business_id_sequences')->insert(['kind' => $kind, 'last_serial' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /**
     * Not undone once IDs have been replaced: the old ones are in the history,
     * and handing them back is a decision, not a rollback.
     */
    public function down(): void
    {
        if (DB::table('business_id_history')->exists()) {
            throw new RuntimeException('Business IDs have been replaced; this is not undone by a rollback.');
        }

        Schema::drop('business_id_history');
        Schema::drop('business_id_sequences');
    }
};
