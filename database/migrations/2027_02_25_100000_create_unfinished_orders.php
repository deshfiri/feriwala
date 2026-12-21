<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders shoppers began at a storefront's checkout and did not place (D98), for
 * the shop to follow up, and each shop's two choices about them.
 *
 * Personal details, kept for a short time: a row is deleted with its order when
 * that is placed at once, and 30 days after the shopper was last there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unfinished_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->foreignId('business_account_id')->constrained('business_accounts')->cascadeOnDelete();
            // The storefront's own name for this basket: the same one again is the same unfinished order.
            $table->string('reference', 64);
            $table->string('status', 20)->default('waiting');
            $table->string('name', 160)->nullable();
            $table->string('mobile', 20);
            $table->string('email', 254)->nullable();
            $table->jsonb('shipping_address')->nullable();
            $table->jsonb('items');
            $table->decimal('goods_total', 19, 2);
            $table->char('currency_code', 3);
            $table->string('resume_url', 600)->nullable();
            $table->string('language', 5)->nullable();
            $table->unsignedSmallInteger('sms_count')->default(0);
            $table->timestamp('sms_sent_at')->nullable();
            // Whether the last SMS went by itself.
            $table->boolean('sms_by_itself')->default(false);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['website_id', 'reference']);
            $table->index(['website_id', 'mobile']);
            $table->index(['business_account_id', 'status', 'last_seen_at']);
            $table->index('last_seen_at');
        });

        DB::statement("ALTER TABLE unfinished_orders ADD CONSTRAINT unfinished_orders_status_known CHECK (status IN ('waiting', 'contacted', 'ordered', 'dismissed'))");
        DB::statement('ALTER TABLE unfinished_orders ADD CONSTRAINT unfinished_orders_total_not_negative CHECK (goods_total >= 0)');

        Schema::table('websites', function (Blueprint $table) {
            // On until the shop turns it off (owner, 2026-12-22).
            $table->boolean('keeps_unfinished_orders')->default(true);
            // Costs the shop money, so off until it turns it on.
            $table->boolean('reminds_unfinished_orders')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->dropColumn(['keeps_unfinished_orders', 'reminds_unfinished_orders']));
        Schema::dropIfExists('unfinished_orders');
    }
};
