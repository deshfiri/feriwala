<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coupon Management, release 3: wholesale coupons (D124, amending D44).
 *
 * - A wholesale coupon can be kept to chosen products and categories, or off
 *   some, and ask for a least number of pieces.
 * - Profit protection: what a product must still earn after any discount, and
 *   what it costs to run, set once for all products and changed for a category
 *   or a product. Nothing is assumed: until the general rule is set, no
 *   wholesale coupon works.
 * - An order keeps what its delivery coupon took off delivery, apart from its
 *   product discount. `orders.delivery` stays what the partner pays for it.
 * - A cart remembers that the partner removed a coupon that applied itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->unsignedInteger('minimum_quantity')->nullable()->after('minimum_spend');
        });

        Schema::create('coupon_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // include | exclude
            $table->string('rule', 10);
            $table->timestamp('created_at')->nullable();

            $table->unique(['coupon_id', 'product_id']);
        });

        Schema::create('coupon_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            // include | exclude
            $table->string('rule', 10);
            $table->timestamp('created_at')->nullable();

            $table->unique(['coupon_id', 'category_id']);
        });

        Schema::create('wholesale_profit_rules', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            // global | category | product
            $table->string('scope', 10);
            $table->foreignId('category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            // What each unit must still earn after a discount, in Taka, and/or
            // as a share of its wholesale selling price, in basis points.
            $table->decimal('minimum_profit', 19, 2)->nullable();
            $table->unsignedInteger('minimum_profit_basis_points')->nullable();
            // What selling one unit costs Banij to run, on top of what it was bought for.
            $table->decimal('operational_cost', 19, 2)->nullable();
            $table->char('currency_code', 3)->default('BDT');
            // False keeps every coupon off it.
            $table->boolean('coupons_allowed')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('category_id');
            $table->unique('product_id');
        });

        DB::statement("CREATE UNIQUE INDEX wholesale_profit_rules_one_global ON wholesale_profit_rules (scope) WHERE scope = 'global'");

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('delivery_discount', 19, 2)->nullable()->after('delivery');
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->boolean('coupon_off')->default(false)->after('coupon_code');
        });
    }

    public function down(): void
    {
        Schema::table('carts', fn (Blueprint $table) => $table->dropColumn('coupon_off'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_discount'));
        Schema::dropIfExists('wholesale_profit_rules');
        Schema::dropIfExists('coupon_categories');
        Schema::dropIfExists('coupon_products');
        Schema::table('coupons', fn (Blueprint $table) => $table->dropColumn('minimum_quantity'));
    }
};
