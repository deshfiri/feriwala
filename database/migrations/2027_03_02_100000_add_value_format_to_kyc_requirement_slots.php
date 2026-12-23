<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a typed answer is (D106): plain text, or a date picked from Banij's own
 * calendar, such as a date of birth or a passport's expiry date. Null is text,
 * which every slot made before this was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_requirement_slots', function (Blueprint $table) {
            $table->string('value_format', 16)->nullable()->after('value_label_bn');
        });
    }

    public function down(): void
    {
        Schema::table('kyc_requirement_slots', function (Blueprint $table) {
            $table->dropColumn('value_format');
        });
    }
};
