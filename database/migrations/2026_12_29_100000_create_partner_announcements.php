<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Updates Banij sends its partners (Admin → Partner updates): one row per
 * update, with its email and SMS wording kept apart because an SMS cannot
 * carry what an email can, and one row per partner and channel so a retried
 * send never reaches anybody twice and the counts are the deliveries' own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_announcements', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            // email, sms, bell — any of them.
            $table->json('channels');
            // all | activated | onboarding | selected, and the chosen accounts.
            $table->string('audience', 20);
            $table->json('account_ids')->nullable();
            $table->string('email_subject', 200)->nullable();
            $table->text('email_body')->nullable();
            $table->string('sms_body', 480)->nullable();
            $table->string('status', 20)->default('sending');
            $table->unsignedInteger('recipients')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('partner_announcement_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 10);
            // sent | skipped | failed
            $table->string('status', 10);
            $table->string('reason', 200)->nullable();
            $table->timestamps();

            $table->unique(['partner_announcement_id', 'business_account_id', 'channel'], 'partner_announcement_delivery_once');
            $table->index(['partner_announcement_id', 'channel', 'status'], 'partner_announcement_delivery_counts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_announcement_deliveries');
        Schema::dropIfExists('partner_announcements');
    }
};
