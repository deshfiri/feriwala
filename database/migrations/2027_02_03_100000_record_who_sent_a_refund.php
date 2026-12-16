<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who sent a refund, and how it was given back when no gateway could (D75).
 *
 * `decided_by` says who approved it. Sending is a step of its own, often by
 * somebody else. `hand_note` is only filled for money given back outside Banij:
 * the words of the person who did it are the record.
 *
 * An undelivered order paid in several payments has a refund request for each, and
 * followed only the last: it is linked to all of them here. And one the gateway
 * turned down still counts as its live refund, until staff reject it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('hand_note')->nullable();
        });

        Schema::create('order_undelivered_refund_requests', function (Blueprint $table) {
            $table->foreignId('order_undelivered_refund_id')->constrained('order_undelivered_refunds')->restrictOnDelete();
            $table->foreignId('refund_request_id')->unique()->constrained('refund_requests')->restrictOnDelete();
            $table->primary(['order_undelivered_refund_id', 'refund_request_id']);
        });

        DB::statement('DROP INDEX order_undelivered_refunds_one_live');
        DB::statement("CREATE UNIQUE INDEX order_undelivered_refunds_one_live ON order_undelivered_refunds (order_id) WHERE status IN ('requested', 'completed', 'failed')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX order_undelivered_refunds_one_live');
        DB::statement("CREATE UNIQUE INDEX order_undelivered_refunds_one_live ON order_undelivered_refunds (order_id) WHERE status IN ('requested', 'completed')");
        Schema::dropIfExists('order_undelivered_refund_requests');

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn('hand_note');
        });
    }
};
