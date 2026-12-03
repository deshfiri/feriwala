<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fraud protection and customer order history (D47).
 *
 * `order_risk_assessments` is what Banij worked out about one order: its score,
 * why, and whether it is waiting for a person. A phone number, an address on
 * the internet and a device are kept only as keyed hashes, good for telling two
 * orders apart and nothing else, and the internet address and device are
 * forgotten after the retention period.
 *
 * `risk_list_entries` is the blacklist and whitelist: Banij's own (no account)
 * or one Partner's, for their shops only.
 *
 * `courier_customer_checks` remembers a courier company's answer for a while,
 * so the same question is not asked again and again. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_risk_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained('business_accounts')->restrictOnDelete();
            $table->foreignId('website_id')->nullable()->constrained('websites')->restrictOnDelete();

            $table->char('mobile_hash', 64)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->char('device_hash', 64)->nullable();
            $table->string('ip_masked', 64)->nullable();
            $table->string('browser', 120)->nullable();
            $table->boolean('is_manual')->default(false);

            $table->unsignedSmallInteger('score')->default(0);
            $table->string('level', 8)->default('low');
            $table->jsonb('signals')->default('[]');
            $table->boolean('is_whitelisted')->default(false);

            $table->string('hold_state', 12)->default('none');
            $table->string('resume_status', 40)->nullable();
            $table->timestamp('held_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['mobile_hash', 'created_at']);
            $table->index(['ip_hash', 'created_at']);
            $table->index(['device_hash', 'created_at']);
            $table->index(['hold_state', 'held_at']);
        });

        Schema::create('risk_list_entries', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            // Empty: Banij's own list, for every shop.
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->restrictOnDelete();
            $table->string('kind', 8);
            $table->string('effect', 8);
            $table->char('value_hash', 64);
            // Encrypted: a number staff can read back; a masked address; a device's short code.
            $table->text('label');
            $table->string('reason', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kind', 'value_hash']);
        });

        Schema::create('courier_customer_checks', function (Blueprint $table): void {
            $table->id();
            $table->char('mobile_hash', 64);
            $table->string('provider', 16);
            $table->jsonb('records');
            $table->timestamp('checked_at');

            $table->unique(['mobile_hash', 'provider']);
            $table->index('checked_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_risk_assessments
                ADD CONSTRAINT order_risk_level_known CHECK (level IN ('low', 'medium', 'high')),
                ADD CONSTRAINT order_risk_hold_known CHECK (hold_state IN ('none', 'held', 'released', 'rejected')),
                ADD CONSTRAINT order_risk_score_range CHECK (score BETWEEN 0 AND 100);

            ALTER TABLE risk_list_entries
                ADD CONSTRAINT risk_list_kind_known CHECK (kind IN ('mobile', 'ip', 'device')),
                ADD CONSTRAINT risk_list_effect_known CHECK (effect IN ('block', 'allow')),
                ADD CONSTRAINT risk_list_partner_mobile_only CHECK (business_account_id IS NULL OR kind = 'mobile');

            -- One say per value on each list: blocked or trusted, never both.
            CREATE UNIQUE INDEX risk_list_entries_one_each
                ON risk_list_entries (COALESCE(business_account_id, 0), kind, value_hash);

            -- A customer is found by their number, across every shop.
            CREATE INDEX orders_website_customer_mobile
                ON orders ((customer->>'mobile')) WHERE source = 'website';

            CREATE INDEX external_customers_phone_tail
                ON external_customers (right(regexp_replace(phone, '\D', '', 'g'), 10)) WHERE phone IS NOT NULL;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS external_customers_phone_tail;
            DROP INDEX IF EXISTS orders_website_customer_mobile;
        SQL);

        Schema::dropIfExists('courier_customer_checks');
        Schema::dropIfExists('risk_list_entries');
        Schema::dropIfExists('order_risk_assessments');
    }
};
