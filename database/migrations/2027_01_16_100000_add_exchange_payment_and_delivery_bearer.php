<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An exchange says how the customer pays what they owe for it, and who pays
 * the replacement's delivery (D35, amended 2027-01-16, Project Owner):
 *
 *   - exchange_payment_method: cash on delivery (the courier collects it with
 *     the replacement) or online (a payment link; the replacement waits for it);
 *   - exchange_delivery_bearer: the customer (added to what they pay), the
 *     Partner (charged to their wallet) or Banij. Null keeps the case's own
 *     responsible party, as every exchange before this did;
 *   - exchange_customer_due: what the customer pays, the dearer replacement's
 *     difference plus the delivery when it is theirs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_returns', function (Blueprint $table) {
            $table->string('exchange_payment_method', 16)->nullable();
            $table->string('exchange_delivery_bearer', 16)->nullable();
            $table->decimal('exchange_customer_due', 19, 2)->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE order_returns
                ADD CONSTRAINT order_returns_exchange_payment_method_known CHECK (
                    exchange_payment_method IS NULL OR exchange_payment_method IN ('cod', 'online')
                ),
                ADD CONSTRAINT order_returns_exchange_delivery_bearer_known CHECK (
                    exchange_delivery_bearer IS NULL OR exchange_delivery_bearer IN ('customer', 'partner', 'banij')
                ),
                ADD CONSTRAINT order_returns_exchange_customer_due_not_negative CHECK (
                    exchange_customer_due IS NULL OR exchange_customer_due >= 0
                )
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE order_returns
                DROP CONSTRAINT IF EXISTS order_returns_exchange_payment_method_known,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_delivery_bearer_known,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_customer_due_not_negative
        SQL);

        Schema::table('order_returns', function (Blueprint $table) {
            $table->dropColumn(['exchange_payment_method', 'exchange_delivery_bearer', 'exchange_customer_due']);
        });
    }
};
