<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A vendor switches a product off at once, but switching it back on is Banij's
 * call (D131, owner 2026-12-26): the vendor asks, staff approve or refuse.
 * The request is kept on the offer until staff decide it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->timestamp('availability_requested_at')->nullable()->after('availability_changed_at');
            $table->text('availability_request_note')->nullable()->after('availability_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->dropColumn(['availability_requested_at', 'availability_request_note']);
        });
    }
};
