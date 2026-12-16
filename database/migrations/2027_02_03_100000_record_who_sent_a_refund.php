<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who sent a refund, and how it was given back when no gateway could (D75).
 *
 * `decided_by` says who approved it. Sending is a step of its own, often by
 * somebody else. `hand_note` is only filled for money given back outside Banij:
 * the words of the person who did it are the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('hand_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn('hand_note');
        });
    }
};
