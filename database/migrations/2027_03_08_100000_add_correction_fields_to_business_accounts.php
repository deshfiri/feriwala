<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A correction names the exact fields to fix (D117), each with an optional
 * note, beside the sections it reopens (D39, D109). The sections stay what
 * the onboarding steps read; the fields are what the partner is shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_accounts', function (Blueprint $table): void {
            $table->jsonb('correction_fields')->nullable()->after('correction_sections');
        });
    }

    public function down(): void
    {
        Schema::table('business_accounts', function (Blueprint $table): void {
            $table->dropColumn('correction_fields');
        });
    }
};
