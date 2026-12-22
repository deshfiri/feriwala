<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each verification section of a round (Identity, Business) is sent and
 * reviewed on its own (Project Owner, 2026-12-23; D110): when each was sent,
 * and what staff decided about it. `section_waiting_at` says a section is
 * waiting for staff while the round as a whole is still being filled in, so
 * the review list can find it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['kyc_submissions', 'supplier_kyc_submissions'] as $rounds) {
            Schema::table($rounds, function (Blueprint $table) {
                $table->jsonb('sections')->nullable();
                $table->timestamp('section_waiting_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['kyc_submissions', 'supplier_kyc_submissions'] as $rounds) {
            Schema::table($rounds, function (Blueprint $table) {
                $table->dropColumn(['sections', 'section_waiting_at']);
            });
        }
    }
};
