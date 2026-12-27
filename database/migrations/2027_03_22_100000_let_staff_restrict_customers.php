<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's features stopped by staff, Banij-wide by mobile number (D137,
 * Release 3): Order Placement, Cash on Delivery and Coupon Usage.
 *
 * A customer has no Banij account and is never merged across websites (D53),
 * so the number itself is what a restriction belongs to: kept as the same keyed
 * hash the block list uses (D47), with the number encrypted beside it for staff
 * to read. A restriction is still one `feature_restrictions` row, now owned by
 * exactly one of a partner, a vendor or a customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restricted_customers', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('mobile_hash', 64)->unique();
            // Encrypted: staff read it; nobody reading the database does.
            $table->text('mobile');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('feature_restrictions', function (Blueprint $table) {
            $table->foreignId('restricted_customer_id')->nullable()->after('supplier_id')
                ->constrained('restricted_customers')->cascadeOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE feature_restrictions DROP CONSTRAINT feature_restrictions_one_owner;

            ALTER TABLE feature_restrictions
                ADD CONSTRAINT feature_restrictions_one_owner CHECK (
                    num_nonnulls(business_account_id, supplier_id, restricted_customer_id) = 1
                );

            CREATE UNIQUE INDEX feature_restrictions_customer_open
                ON feature_restrictions (restricted_customer_id, feature)
                WHERE restricted_customer_id IS NOT NULL AND ended_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM feature_restrictions WHERE restricted_customer_id IS NOT NULL;
            DROP INDEX IF EXISTS feature_restrictions_customer_open;
            ALTER TABLE feature_restrictions DROP CONSTRAINT feature_restrictions_one_owner;
            ALTER TABLE feature_restrictions
                ADD CONSTRAINT feature_restrictions_one_owner CHECK (
                    (business_account_id IS NULL) <> (supplier_id IS NULL)
                );
            SQL);

        Schema::table('feature_restrictions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('restricted_customer_id');
        });

        Schema::dropIfExists('restricted_customers');
    }
};
