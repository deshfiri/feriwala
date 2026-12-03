<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The coupons a partner makes for their own website (D44).
 *
 * A code belongs to one website and is unique there whatever its letter case.
 * `amount_off` is set on a fixed coupon and `percent_off` on a percentage one,
 * never both. What it applies to is kept in the four link tables. Each use
 * names its order; whether it counts is read from that order, so a cancelled
 * order gives its use back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_coupons', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('description', 255)->nullable();
            $table->string('type', 10);
            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('amount_off', 19, 2)->nullable();
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->decimal('min_order_amount', 19, 2)->nullable();
            $table->decimal('max_discount_amount', 19, 2)->nullable();
            $table->string('applies_to', 12)->default('all');
            $table->boolean('include_subcategories')->default(true);
            $table->unsignedInteger('eligible_quantity')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('usage_limit_per_customer')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['website_id', 'is_active']);
        });

        Schema::create('website_coupon_products', function (Blueprint $table) {
            $table->foreignId('website_coupon_id')->constrained('website_coupons')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->primary(['website_coupon_id', 'product_id']);
        });

        Schema::create('website_coupon_categories', function (Blueprint $table) {
            $table->foreignId('website_coupon_id')->constrained('website_coupons')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->primary(['website_coupon_id', 'category_id']);
        });

        Schema::create('website_coupon_brands', function (Blueprint $table) {
            $table->foreignId('website_coupon_id')->constrained('website_coupons')->cascadeOnDelete();
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->primary(['website_coupon_id', 'brand_id']);
        });

        Schema::create('website_coupon_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_coupon_id')->constrained('website_coupons')->cascadeOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->foreignId('website_customer_id')->constrained('website_customers')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['website_coupon_id', 'website_customer_id']);
        });

        DB::statement('CREATE UNIQUE INDEX website_coupons_code_unique ON website_coupons (website_id, upper(code))');

        // The database holds the same rules the form does.
        DB::statement("ALTER TABLE website_coupons ADD CONSTRAINT website_coupons_value_check CHECK (
            (type = 'fixed' AND amount_off IS NOT NULL AND amount_off > 0 AND percent_off IS NULL)
            OR (type = 'percent' AND percent_off IS NOT NULL AND percent_off > 0 AND percent_off <= 100 AND amount_off IS NULL)
        )");
        DB::statement("ALTER TABLE website_coupons ADD CONSTRAINT website_coupons_scope_check CHECK (applies_to IN ('all', 'categories', 'products', 'brands'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('website_coupon_uses');
        Schema::dropIfExists('website_coupon_brands');
        Schema::dropIfExists('website_coupon_shop_categories');
        Schema::dropIfExists('website_coupon_categories');
        Schema::dropIfExists('website_coupon_products');
        Schema::dropIfExists('website_coupons');
    }
};
