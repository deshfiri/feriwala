<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bank directory now comes from one file, `bdbanks.json` (see
 * database/data/bangladesh-bank/NOTICE.md), in place of the three earlier
 * files. Each bank in it says where its branch list was checked and, when
 * it cannot take payments, why — kept on `bd_banks`. The import ledger gets
 * one checksum for the one file; the three earlier checksums stay for the
 * rows already written and are left empty from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bd_banks', function (Blueprint $table) {
            $table->text('payable_reason')->nullable()->after('payable');
            $table->string('source_url', 255)->nullable()->after('branch_count');
            $table->string('source_kind', 32)->nullable()->after('source_url');
            $table->date('source_checked_on')->nullable()->after('source_kind');
        });

        Schema::table('bd_bank_imports', function (Blueprint $table) {
            $table->string('checksum_source', 64)->nullable()->after('id');
            $table->string('checksum_flat', 64)->nullable()->change();
            $table->string('checksum_website', 64)->nullable()->change();
            $table->string('checksum_audit', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('bd_bank_imports', function (Blueprint $table) {
            $table->dropColumn('checksum_source');
        });

        Schema::table('bd_banks', function (Blueprint $table) {
            $table->dropColumn(['payable_reason', 'source_url', 'source_kind', 'source_checked_on']);
        });
    }
};
