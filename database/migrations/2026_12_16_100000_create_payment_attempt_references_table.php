<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every transaction id a payment was sent to a gateway under, not just the last.
 *
 * EPS takes a new merchant transaction id for each attempt, and the payment
 * remembered only the newest in `gateway_reference`. A customer who reopened the
 * payment link and then paid in the first tab paid under an id nothing matched:
 * the IPN was refused as an unknown payment and the money went unrecorded. Each
 * id is kept here, unique across all payments, and every return, notification
 * and status check matches against all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempt_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('gateway', 40);
            $table->string('reference', 64)->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['payment_id', 'id']);
        });

        // The attempt each EPS payment already carries is its first recorded one.
        DB::statement(<<<'SQL'
            INSERT INTO payment_attempt_references (payment_id, gateway, reference, created_at)
            SELECT id, gateway, gateway_reference, COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)
            FROM payments
            WHERE gateway = 'eps' AND gateway_reference IS NOT NULL AND gateway_reference <> ''
            ON CONFLICT (reference) DO NOTHING
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempt_references');
    }
};
