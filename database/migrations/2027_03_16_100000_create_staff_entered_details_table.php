<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identity and business numbers staff type in by hand (D134).
 *
 * Their KYC never asked for them, or the round is closed (after activation),
 * so they cannot go into it: they are kept here instead, one per field, for a
 * partner or a vendor. The KYC itself stays exactly as it was reviewed; what
 * it holds always comes first. Values are encrypted at rest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_entered_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->cascadeOnDelete();
            $table->string('field', 40);
            // The identity document a number or a date of birth belongs to.
            $table->string('document', 60)->nullable();
            $table->text('value');
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_entered_details
                ADD CONSTRAINT staff_entered_details_one_owner CHECK (
                    (business_account_id IS NULL) <> (supplier_id IS NULL)
                );

            ALTER TABLE staff_entered_details
                ADD CONSTRAINT staff_entered_details_field_known CHECK (
                    field IN ('id_number', 'date_of_birth', 'trade_licence_number', 'tin_number', 'bin_number')
                );

            CREATE UNIQUE INDEX staff_entered_details_partner_field
                ON staff_entered_details (business_account_id, field) WHERE business_account_id IS NOT NULL;

            CREATE UNIQUE INDEX staff_entered_details_vendor_field
                ON staff_entered_details (supplier_id, field) WHERE supplier_id IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_entered_details');
    }
};
