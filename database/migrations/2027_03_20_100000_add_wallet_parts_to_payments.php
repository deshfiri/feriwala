<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Part from the wallet, the rest online (D138).
 *
 * A payment the gateway takes may have a wallet part beside it: a payment of its
 * own, from the wallet, for what the wallet covers. While the payer is at the
 * gateway the wallet part's money is set aside (`wallet_claim_id`, a reservation
 * in the wallet); it is spent only when the online payment is confirmed, and
 * given back when that payment fails, runs out of time or is cancelled.
 *
 * A wholesale cart remembers that it is paid this way (`pay_part_from_wallet`),
 * beside the gateway that takes the rest.
 *
 * Additive and safe to roll back: no existing row is touched, and every payment
 * and cart made before keeps the meaning it had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            // One wallet part for one online payment, never two.
            $table->foreignId('wallet_part_of_payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('wallet_claim_id')->nullable()->unique()->constrained('wallet_transactions')->restrictOnDelete();
        });

        // Still one payment an order is placed with; its wallet part is the one
        // other wholesale payment that may name the order, and only one may.
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS payments_one_wholesale_payment_per_order;
            CREATE UNIQUE INDEX payments_one_wholesale_payment_per_order ON payments (payable_type, payable_id)
                WHERE purpose = 'wholesale_order' AND payable_id IS NOT NULL AND wallet_part_of_payment_id IS NULL;
        SQL);

        Schema::table('carts', function (Blueprint $table): void {
            $table->boolean('pay_part_from_wallet')->default(false);
        });
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS payments_one_wholesale_payment_per_order;
            CREATE UNIQUE INDEX payments_one_wholesale_payment_per_order ON payments (payable_type, payable_id)
                WHERE purpose = 'wholesale_order' AND payable_id IS NOT NULL;
        SQL);

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn('pay_part_from_wallet');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('wallet_claim_id');
            $table->dropConstrainedForeignId('wallet_part_of_payment_id');
        });
    }
};
