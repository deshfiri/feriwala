<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The payment gateway fee on a storefront order paid online (D54).
 *
 *  - `payment_fee`: what the customer paid on top for it (zero unless the
 *    storefront has its customers cover the fee), part of the order total;
 *  - `payment_fee_percent`, `payment_fee_payer`: the rate and who covers it,
 *    frozen when the order is placed (null on cash on delivery and on every
 *    order placed before D54, which settle exactly as before).
 *
 * The total check now counts the fee, and the three columns can never change
 * after the order is placed: a fee is agreed once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('payment_fee', 19, 2)->default('0.00')->after('cod_fee');
            $table->decimal('payment_fee_percent', 5, 2)->nullable()->after('payment_fee');
            $table->string('payment_fee_payer', 10)->nullable()->after('payment_fee_percent');
        });

        DB::connection()->getPdo()->exec(<<<'SQL'
            ALTER TABLE orders
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee + payment_fee
                ),
                ADD CONSTRAINT orders_payment_fee_not_negative CHECK (payment_fee >= 0),
                ADD CONSTRAINT orders_payment_fee_payer_known CHECK (
                    payment_fee_payer IS NULL OR payment_fee_payer IN ('partner', 'customer')
                ),
                ADD CONSTRAINT orders_payment_fee_only_customer_paid CHECK (
                    payment_fee = 0 OR payment_fee_payer = 'customer'
                );

            CREATE OR REPLACE FUNCTION feriwala_order_payment_fee_is_fixed() RETURNS trigger AS $$
            BEGIN
                IF NEW.payment_fee IS DISTINCT FROM OLD.payment_fee
                    OR NEW.payment_fee_percent IS DISTINCT FROM OLD.payment_fee_percent
                    OR NEW.payment_fee_payer IS DISTINCT FROM OLD.payment_fee_payer THEN
                    RAISE EXCEPTION 'orders: the payment gateway fee is fixed when the order is placed (D54)'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER orders_payment_fee_is_fixed BEFORE UPDATE ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_payment_fee_is_fixed();
            SQL);
    }

    public function down(): void
    {
        DB::connection()->getPdo()->exec(<<<'SQL'
            DROP TRIGGER IF EXISTS orders_payment_fee_is_fixed ON orders;
            DROP FUNCTION IF EXISTS feriwala_order_payment_fee_is_fixed();
            ALTER TABLE orders
                DROP CONSTRAINT IF EXISTS orders_payment_fee_only_customer_paid,
                DROP CONSTRAINT IF EXISTS orders_payment_fee_payer_known,
                DROP CONSTRAINT IF EXISTS orders_payment_fee_not_negative,
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee
                );
            SQL);

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['payment_fee', 'payment_fee_percent', 'payment_fee_payer']);
        });
    }
};
