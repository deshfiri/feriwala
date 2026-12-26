<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One feature of a partner or a vendor stopped by staff, without suspending
 * the account (D137).
 *
 * A row is never deleted: removing or running out closes it (`ended_at`), so
 * the account's restrictions are also their history. Whether one is in force
 * is read from the clock every time (`ends_at` in the future, or none, and not
 * closed), so a restriction stops the moment it ends even when the sweep that
 * closes it has not run yet.
 *
 * At most one open row per account and feature; a second is refused by the
 * partial unique indexes, which is what makes applying twice harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_restrictions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->cascadeOnDelete();
            $table->string('feature', 40);
            // Staff only: never shown to the account or sent to it.
            $table->text('reason');
            $table->timestampTz('starts_at');
            // Null: until somebody removes it.
            $table->timestampTz('ends_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('changed_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ended_at')->nullable();
            // removed (by a person) or expired (its time ran out).
            $table->string('end_kind', 20)->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('end_reason')->nullable();
            $table->timestamps();

            $table->index(['ended_at', 'ends_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE feature_restrictions
                ADD CONSTRAINT feature_restrictions_one_owner CHECK (
                    (business_account_id IS NULL) <> (supplier_id IS NULL)
                );

            ALTER TABLE feature_restrictions
                ADD CONSTRAINT feature_restrictions_end_kind_known CHECK (
                    (ended_at IS NULL AND end_kind IS NULL)
                    OR (ended_at IS NOT NULL AND end_kind IN ('removed', 'expired'))
                );

            ALTER TABLE feature_restrictions
                ADD CONSTRAINT feature_restrictions_ends_after_start CHECK (
                    ends_at IS NULL OR ends_at > starts_at
                );

            CREATE UNIQUE INDEX feature_restrictions_partner_open
                ON feature_restrictions (business_account_id, feature)
                WHERE business_account_id IS NOT NULL AND ended_at IS NULL;

            CREATE UNIQUE INDEX feature_restrictions_vendor_open
                ON feature_restrictions (supplier_id, feature)
                WHERE supplier_id IS NOT NULL AND ended_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_restrictions');
    }
};
