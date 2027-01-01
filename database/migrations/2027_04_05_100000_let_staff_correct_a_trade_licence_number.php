<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff may correct a trade licence number the partner gave in their KYC
 * (D164). The KYC keeps what they gave; the correction keeps beside it the
 * number it was made for (encrypted at rest), so a different number given in
 * a later KYC is never hidden by an old correction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_entered_details', function (Blueprint $table) {
            $table->text('corrects')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('staff_entered_details', function (Blueprint $table) {
            $table->dropColumn('corrects');
        });
    }
};
