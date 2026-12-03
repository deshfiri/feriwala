<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banij payment hub links (D41): `/pay/{token}` sends a storefront's customer
 * straight to the gateway. Only the token's SHA-256 is kept; it is bound to
 * one payment, its order and its website, and expires. The hosted checkout
 * address a link last opened is remembered for a few minutes, so opening the
 * link again reuses that session instead of starting another one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_link_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->string('gateway', 40)->nullable();
            $table->text('checkout_url')->nullable();
            $table->timestamp('checkout_url_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->timestamps();

            $table->index(['payment_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_link_tokens');
    }
};
