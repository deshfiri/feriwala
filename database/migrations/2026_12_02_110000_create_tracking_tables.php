<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing and conversion tracking for partner storefronts (Google, Meta,
 * TikTok).
 *
 * - `website_tracking_integrations`: one row per website and platform. Public
 *   identifiers (container, measurement and pixel ids, verification codes) in
 *   `settings`; server-side secrets (GA4 API secret, Conversions API and Events
 *   API tokens) encrypted in `credentials` and never sent to a browser.
 * - `tracking_events`: every server-side event Banij sends for a website, one
 *   row per platform, with its delivery state. `(integration_id, event_id)` is
 *   unique, which is what makes a purchase count once however often it is asked.
 * - `order_tracking_contexts`: what the storefront knew about the visitor when
 *   the order was placed (consent, click ids, UTM, analytics client id, browser
 *   cookies), keyed by the storefront's order reference so it exists before the
 *   order does.
 * - `websites.tracking_options`: when a cash-on-delivery order counts as a
 *   purchase, the consent mode, and whether fulfilment milestones are reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->jsonb('tracking_options')->nullable();
        });

        Schema::create('website_tracking_integrations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('platform', 16);
            $table->boolean('is_enabled')->default(false);
            $table->jsonb('settings')->nullable();
            $table->text('credentials')->nullable();
            $table->string('status', 16)->default('not_tested');
            $table->timestamp('status_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('feed_last_fetched_at')->nullable();
            $table->unsignedInteger('feed_item_count')->nullable();
            $table->timestamps();

            $table->unique(['website_id', 'platform']);
        });

        DB::statement("ALTER TABLE website_tracking_integrations ADD CONSTRAINT website_tracking_integrations_platform_known CHECK (platform IN ('google', 'meta', 'tiktok'))");

        Schema::create('tracking_events', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('website_tracking_integrations')->cascadeOnDelete();
            $table->string('platform', 16);
            $table->string('event', 40);
            $table->string('platform_event', 60);
            $table->string('event_id', 120);
            $table->string('source', 16);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->jsonb('payload');
            $table->string('status', 12)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('duplicates')->default(0);
            $table->boolean('is_test')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['integration_id', 'event_id']);
            $table->index(['website_id', 'status', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
        });

        DB::statement("ALTER TABLE tracking_events ADD CONSTRAINT tracking_events_status_known CHECK (status IN ('pending', 'sent', 'failed', 'skipped'))");

        Schema::create('order_tracking_contexts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('storefront_order_reference', 64);
            $table->foreignId('order_id')->nullable()->constrained('orders')->cascadeOnDelete();
            $table->jsonb('context');
            $table->timestamps();

            $table->unique(['website_id', 'storefront_order_reference']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_tracking_contexts');
        Schema::dropIfExists('tracking_events');
        Schema::dropIfExists('website_tracking_integrations');

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('tracking_options');
        });
    }
};
