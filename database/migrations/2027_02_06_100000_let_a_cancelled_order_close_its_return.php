<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A parcel the courier cancelled is expected back in Returns. When staff then
 * cancel the order with its goods still in the warehouse, the order's own
 * cancellation puts them back on sale, so that return is closed: received as
 * well, it would put the same units back a second time (2026-12-17).
 *
 * One more reason a return may be closed for. Nothing already closed changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->allow("'sent_again', 'delivered', 'order_cancelled'");
    }

    public function down(): void
    {
        DB::table('courier_returns')->where('cancel_reason', 'order_cancelled')->update(['cancel_reason' => 'sent_again']);
        $this->allow("'sent_again', 'delivered'");
    }

    private function allow(string $reasons): void
    {
        DB::unprepared(<<<SQL
            ALTER TABLE courier_returns DROP CONSTRAINT courier_returns_cancelled_has_reason;
            ALTER TABLE courier_returns ADD CONSTRAINT courier_returns_cancelled_has_reason CHECK (
                status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancel_reason IN ({$reasons}))
            );
            SQL);
    }
};
