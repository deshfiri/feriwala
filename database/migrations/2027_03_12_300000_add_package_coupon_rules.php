<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coupon Management, release 2: the package side (D124).
 *
 * - A package gets a minimum selling price. No coupon takes a package below
 *   it, and until staff set one no coupon works on the package at all
 *   (Project Owner, 2026-12-24). Null is "not set", never ৳0.
 * - A package coupon says which purchases it works on: a new package,
 *   an upgrade, a renewal, a renewal after the term ran out. Every coupon that
 *   exists worked on a new package only, so it keeps exactly that.
 * - A coupon is limited to chosen packages, or kept from some, in its own
 *   table. The single package a coupon named becomes its one chosen package.
 * - A coupon can apply itself when nobody types a code, the best one first,
 *   and by priority when two give the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('minimum_price', 19, 2)->nullable()->after('renewal_fee');
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->jsonb('purchases')->nullable()->after('applies_to');
            $table->boolean('automatic')->default(false)->after('assigned_only');
            $table->unsignedInteger('priority')->default(0)->after('automatic');

            $table->index(['module', 'automatic', 'is_active']);
        });

        DB::statement("UPDATE coupons SET purchases = '[\"activation\"]'::jsonb WHERE module = 'package'");

        Schema::create('coupon_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            // include | exclude
            $table->string('rule', 10);
            $table->timestamp('created_at')->nullable();

            $table->unique(['coupon_id', 'package_id']);
        });

        DB::statement(<<<'SQL'
            INSERT INTO coupon_packages (coupon_id, package_id, rule, created_at)
            SELECT id, package_id, 'include', now() FROM coupons WHERE package_id IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_packages');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropIndex(['module', 'automatic', 'is_active']);
            $table->dropColumn(['purchases', 'automatic', 'priority']);
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('minimum_price');
        });
    }
};
