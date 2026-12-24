<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coupon Management (Project Owner, 2026-12-24; D124): Banij's coupons grow
 * from one package list into one place for package and wholesale coupons.
 *
 * Every new rule is optional, and an empty one is stored as null, which reads
 * "no limit" everywhere: a budget of null is unlimited, never ৳0. Coupons that
 * exist keep working exactly as before: they are package coupons (or wholesale
 * ones, by what they apply to), open to anyone, with no budget, at version 1.
 *
 * Nothing here is deleted later: a coupon is archived, an assignment revoked,
 * and the history only grows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            // Package coupons and wholesale coupons never cross (D124).
            $table->string('module', 20)->default('package')->after('code');
            $table->text('description')->nullable()->after('name');
            // anyone | first_purchase | returning
            $table->string('audience', 20)->default('anyone')->after('per_account_limit');
            // Only the partners staff give it to may use it.
            $table->boolean('assigned_only')->default(false)->after('audience');
            // Discount budgets, flat Taka; null is no budget.
            $table->decimal('budget_total', 19, 2)->nullable()->after('assigned_only');
            $table->decimal('budget_daily', 19, 2)->nullable()->after('budget_total');
            $table->decimal('budget_per_partner', 19, 2)->nullable()->after('budget_daily');
            // reduce | refuse: what happens when the discount is more than a budget has left.
            $table->string('over_limit', 10)->default('reduce')->after('budget_per_partner');
            // A paid purchase refunded in full gives its use and budget back.
            $table->boolean('give_back_on_refund')->default(true)->after('over_limit');
            $table->unsignedInteger('version')->default(1)->after('give_back_on_refund');
            $table->timestamp('archived_at')->nullable()->after('is_active');
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();

            $table->index(['module', 'archived_at']);
        });

        DB::statement("UPDATE coupons SET module = 'wholesale' WHERE applies_to = 'wholesale_order'");

        // The terms a coupon had at each version: a purchase names the version it used.
        Schema::create('coupon_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('terms');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['coupon_id', 'version']);
        });

        // Partners a coupon is limited to, or kept from.
        Schema::create('coupon_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_account_id')->constrained()->cascadeOnDelete();
            // include | exclude
            $table->string('rule', 10);
            $table->timestamp('created_at')->nullable();

            $table->unique(['coupon_id', 'business_account_id']);
            $table->index('business_account_id');
        });

        // A coupon staff gave one partner, with its own end and number of uses.
        Schema::create('coupon_assignments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            // null: as many as the coupon's own limit per partner allows.
            $table->unsignedInteger('uses_allowed')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_account_id', 'revoked_at']);
        });

        // One live assignment per partner and coupon; a revoked one stays as history.
        DB::statement('CREATE UNIQUE INDEX coupon_assignments_live_unique ON coupon_assignments (coupon_id, business_account_id) WHERE revoked_at IS NULL');

        Schema::table('coupon_redemptions', function (Blueprint $table) {
            $table->unsignedInteger('coupon_version')->nullable()->after('coupon_id');
            // manual | automatic | assigned
            $table->string('method', 20)->default('manual')->after('status');
            $table->foreignId('coupon_assignment_id')->nullable()->after('business_account_id')->constrained()->nullOnDelete();
            // What the coupon asked for, before a budget lowered it.
            $table->decimal('requested_amount', 19, 2)->nullable()->after('amount');
            // The coupon's terms and the sum, as they stood when it was held.
            $table->jsonb('snapshot')->nullable()->after('currency_code');
            $table->timestamp('returned_at')->nullable()->after('released_at');

            $table->index(['coupon_id', 'reserved_at']);
        });

        // Everything that happened to a coupon, in order. Only ever added to.
        Schema::create('coupon_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('coupon_redemption_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 40);
            $table->decimal('amount', 19, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('details')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['coupon_id', 'created_at']);
        });

        // Every coupon that exists starts its history at version 1.
        DB::statement(<<<'SQL'
            INSERT INTO coupon_versions (coupon_id, version, terms, changed_by, created_at)
            SELECT id, 1, jsonb_build_object(
                'code', code, 'module', module, 'discount_type', discount_type,
                'percent_basis_points', CASE WHEN discount_type = 'percentage' THEN value END,
                'amount', amount, 'applies_to', applies_to, 'package_id', package_id,
                'minimum_spend', minimum_spend, 'maximum_discount', maximum_discount,
                'usage_limit', usage_limit, 'per_account_limit', per_account_limit,
                'effective_from', effective_from, 'effective_until', effective_until
            ), created_by, created_at
            FROM coupons
            SQL);

        DB::statement('UPDATE coupon_redemptions SET coupon_version = 1');
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_events');

        Schema::table('coupon_redemptions', function (Blueprint $table) {
            $table->dropIndex(['coupon_id', 'reserved_at']);
            $table->dropConstrainedForeignId('coupon_assignment_id');
            $table->dropColumn(['coupon_version', 'method', 'requested_amount', 'snapshot', 'returned_at']);
        });

        Schema::dropIfExists('coupon_assignments');
        Schema::dropIfExists('coupon_partners');
        Schema::dropIfExists('coupon_versions');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropIndex(['module', 'archived_at']);
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn([
                'module', 'description', 'audience', 'assigned_only', 'budget_total', 'budget_daily',
                'budget_per_partner', 'over_limit', 'give_back_on_refund', 'version', 'archived_at',
            ]);
        });
    }
};
