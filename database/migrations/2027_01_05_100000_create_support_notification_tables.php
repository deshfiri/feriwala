<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telling partners what happened to their support tickets, by email always and
 * by SMS when switched on.
 *
 *   - support_agent_signatures: how each agent signs the emails a reply sends.
 *     An agent without one signs with the company's default signature.
 *   - support_notification_deliveries: one row per email or SMS a ticket update
 *     sends to one person: pending, sent, failed or skipped, with the error. Its
 *     dedupe key is unique, so a retried event never sends twice.
 *   - short_links: short, unguessable addresses for SMS ("/t/Ab3xK9pQ2z")
 *     that only redirect; the page they lead to still checks who is signed in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_agent_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('full_name', 120)->nullable();
            $table->string('designation', 120)->nullable();
            $table->string('department', 120)->nullable();
            // When filled, used as written instead of the composed signature.
            $table->text('custom_signature')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('support_notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The agent the update came from, whose signature it carries; null for the partner's own actions.
            $table->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('support_ticket_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 32);
            $table->string('channel', 8);
            $table->string('recipient', 191)->nullable();
            $table->string('ticket_status', 32);
            $table->string('status', 16)->default('pending');
            $table->foreignId('sms_message_id')->nullable()->constrained('sms_messages')->nullOnDelete();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->string('dedupe_key', 64)->unique();
            $table->timestamp('occurred_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['support_ticket_id', 'created_at']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('short_links', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('purpose', 32);
            // A path on this site, never an outside address.
            $table->string('target', 500);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamp('last_clicked_at')->nullable();
            $table->timestamps();

            $table->index(['purpose', 'user_id', 'target']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_links');
        Schema::dropIfExists('support_notification_deliveries');
        Schema::dropIfExists('support_agent_signatures');
    }
};
