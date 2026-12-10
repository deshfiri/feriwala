<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Undelivered orders (D56): sending one again, and refunding one the customer
 * no longer wants.
 *
 * `order_redeliveries` is each new delivery attempt after a failed one: which
 * attempt it is, what the extra trip costs and who bears it. Append-only.
 *
 * `order_undelivered_refunds` links an undelivered order to the refund request
 * opened for it when the customer asked for their money back. The refund
 * request is the truth about the money; this row follows it.
 *
 * Delivery outcomes now record the attempt they belong to, so correcting the
 * outcome of a later attempt never reverses the charges of an earlier one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt')->default(1);
        });

        Schema::create('order_redeliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            // The attempt this starts: 2 for the first resend.
            $table->unsignedSmallInteger('attempt');
            $table->string('delivery_status_before', 32);
            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('charge_amount', 19, 2)->default(0);
            $table->string('responsibility', 16)->nullable();
            $table->jsonb('responsibility_split')->nullable();
            $table->text('reason');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['order_id', 'attempt']);
        });

        Schema::create('order_undelivered_refunds', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('refund_request_id')->unique()->constrained('refund_requests')->restrictOnDelete();
            $table->decimal('amount', 19, 2);
            $table->char('currency_code', 3)->default('BDT');
            $table->text('reason');
            $table->string('status', 16)->default('requested');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_delivery_charges DROP CONSTRAINT order_delivery_charges_kind_known;
            ALTER TABLE order_delivery_charges ADD CONSTRAINT order_delivery_charges_kind_known CHECK (
                kind IN ('delivery_shortfall', 'return_charge', 'cod_shortfall', 'redelivery')
            );

            ALTER TABLE order_delivery_outcomes
                ADD CONSTRAINT order_delivery_outcomes_attempt_positive CHECK (attempt >= 1);

            ALTER TABLE order_redeliveries
                ADD CONSTRAINT order_redeliveries_attempt_after_first CHECK (attempt >= 2),
                ADD CONSTRAINT order_redeliveries_charge_not_negative CHECK (charge_amount >= 0),
                ADD CONSTRAINT order_redeliveries_charge_has_responsibility CHECK (
                    charge_amount = 0 OR responsibility IN ('partner', 'banij', 'customer', 'courier', 'shared')
                ),
                ADD CONSTRAINT order_redeliveries_reason_present CHECK (length(btrim(reason)) > 0),
                ADD CONSTRAINT order_redeliveries_currency_is_iso CHECK (currency_code ~ '^[A-Z]{3}$');

            ALTER TABLE order_undelivered_refunds
                ADD CONSTRAINT order_undelivered_refunds_amount_positive CHECK (amount > 0),
                ADD CONSTRAINT order_undelivered_refunds_status_known CHECK (
                    status IN ('requested', 'completed', 'rejected', 'failed')
                ),
                ADD CONSTRAINT order_undelivered_refunds_reason_present CHECK (length(btrim(reason)) > 0),
                ADD CONSTRAINT order_undelivered_refunds_currency_is_iso CHECK (currency_code ~ '^[A-Z]{3}$');

            -- At most one refund in progress or done per order.
            CREATE UNIQUE INDEX order_undelivered_refunds_one_live
                ON order_undelivered_refunds (order_id) WHERE status IN ('requested', 'completed');

            CREATE TRIGGER order_redeliveries_no_update
                BEFORE UPDATE ON order_redeliveries
                FOR EACH ROW EXECUTE FUNCTION feriwala_status_history_is_append_only();
            CREATE TRIGGER order_redeliveries_no_delete
                BEFORE DELETE ON order_redeliveries
                FOR EACH ROW EXECUTE FUNCTION feriwala_status_history_is_append_only();

            CREATE TRIGGER order_undelivered_refunds_locked_columns
                BEFORE UPDATE OF public_id, order_id, refund_request_id, amount, currency_code, reason
                ON order_undelivered_refunds
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'order_id', 'refund_request_id', 'amount', 'currency_code', 'reason'
                );
            CREATE TRIGGER order_undelivered_refunds_no_delete
                BEFORE DELETE ON order_undelivered_refunds
                FOR EACH ROW EXECUTE FUNCTION feriwala_return_records_are_never_deleted();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_undelivered_refunds_no_delete ON order_undelivered_refunds;
            DROP TRIGGER IF EXISTS order_undelivered_refunds_locked_columns ON order_undelivered_refunds;
            DROP TRIGGER IF EXISTS order_redeliveries_no_delete ON order_redeliveries;
            DROP TRIGGER IF EXISTS order_redeliveries_no_update ON order_redeliveries;
            ALTER TABLE order_delivery_charges DROP CONSTRAINT IF EXISTS order_delivery_charges_kind_known;
            ALTER TABLE order_delivery_charges ADD CONSTRAINT order_delivery_charges_kind_known CHECK (
                kind IN ('delivery_shortfall', 'return_charge', 'cod_shortfall')
            );
        SQL);

        Schema::dropIfExists('order_undelivered_refunds');
        Schema::dropIfExists('order_redeliveries');

        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->dropColumn('attempt');
        });
    }
};
