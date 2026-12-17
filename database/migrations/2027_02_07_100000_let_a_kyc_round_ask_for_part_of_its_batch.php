<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff can ask a trading partner to verify only some things again — identity,
 * or the trade licence, or the TIN — rather than the whole batch (Project
 * Owner, 2026-12-17). What was asked for is kept on the round: the batch's
 * requirement keys, and whether the selfie is wanted. Null asks for the whole
 * batch, which is what every round so far has done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_submissions', function (Blueprint $table) {
            $table->jsonb('requested_items')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kyc_submissions', function (Blueprint $table) {
            $table->dropColumn('requested_items');
        });
    }
};
