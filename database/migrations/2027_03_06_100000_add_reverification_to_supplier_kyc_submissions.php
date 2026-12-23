<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Vendor that is already active can be asked to verify part of their KYC
 * again: a document has expired, or one has become required (Project Owner,
 * 2026-12-23; D114). That is a new round on the same Vendor, as it is for a
 * Partner, and it says so: why it was opened, what the Vendor was told, and
 * which sections it asks for. Every round before this one was the Vendor's
 * first, so they are all "onboarding".
 *
 * Asked again exactly as a Partner is (Project Owner, 2026-12-23: "for vendor
 * and for the partner ... there will be no different"): who asked, by when,
 * what it costs the Vendor while it is open, and when the reminder went out and
 * the deadline was acted on, so each happens once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_kyc_submissions', function (Blueprint $table) {
            $table->string('purpose', 24)->default('onboarding')->index();
            $table->jsonb('requested_items')->nullable();
            $table->text('request_reason')->nullable();
            $table->text('request_instructions')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deadline_at')->nullable()->index();
            $table->jsonb('consequences')->nullable();
            $table->timestamp('deadline_warned_at')->nullable();
            $table->timestamp('deadline_enforced_at')->nullable();
            // Suspended by Banij because the deadline passed: lifted when it is approved.
            $table->boolean('suspended_for_deadline')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('supplier_kyc_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by');
            $table->dropColumn([
                'purpose', 'requested_items', 'request_reason', 'request_instructions', 'requested_at',
                'deadline_at', 'consequences', 'deadline_warned_at', 'deadline_enforced_at', 'suspended_for_deadline',
            ]);
        });
    }
};
