<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A vendor earns when Banij approves the goods it received (D131, release 3).
 *
 * - `supplier_payables.earning_rule`: every payable that exists today keeps
 *   the rule it was made under (`delivery_and_payment`: delivered to the
 *   customer and paid for, then settled by staff). Every payable made from now
 *   on is `goods_approval`: earned, and paid into the vendor's wallet, the
 *   moment Banij approves the goods, for the approved units only. The rule is
 *   locked once written.
 * - `supplier_payables.supplier_goods_receipt_id`: the check that earned it.
 * - `supplier_payable_reversals.kind`: a reversal is a customer return (the
 *   old rule only), units Banij did not approve (`not_approved`), or units
 *   Banij claimed back from the vendor later (`vendor_claim`, e.g. found
 *   faulty). Only a customer return names a return line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payables', function (Blueprint $table) {
            $table->string('earning_rule', 24)->default('delivery_and_payment')->after('triggering_event');
            $table->foreignId('supplier_goods_receipt_id')->nullable()->unique()->after('eligible_at')->constrained()->restrictOnDelete();
        });

        Schema::table('supplier_payable_reversals', function (Blueprint $table) {
            $table->string('kind', 24)->default('customer_return')->after('supplier_payable_id');
            $table->foreignId('supplier_goods_receipt_id')->nullable()->after('order_return_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->after('reason')->constrained('users')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_payables ALTER COLUMN earning_rule SET DEFAULT 'goods_approval';

            ALTER TABLE supplier_payables
                ADD CONSTRAINT supplier_payables_earning_rule_known CHECK (
                    earning_rule IN ('delivery_and_payment', 'goods_approval')
                ),
                DROP CONSTRAINT supplier_payables_eligible_is_earned;

            ALTER TABLE supplier_payables
                ADD CONSTRAINT supplier_payables_eligible_is_earned CHECK (
                    eligible_at IS NULL
                    OR (earning_rule = 'delivery_and_payment' AND delivered_at IS NOT NULL AND payment_settled_at IS NOT NULL)
                    OR (earning_rule = 'goods_approval' AND supplier_goods_receipt_id IS NOT NULL)
                );

            DROP TRIGGER supplier_payables_locked_columns ON supplier_payables;

            CREATE TRIGGER supplier_payables_locked_columns
                BEFORE UPDATE OF public_id, reference, supplier_id, order_id, order_item_id, supplier_offer_id,
                    supplier_offer_price_change_id, quantity, supplier_rate, gross_amount, currency_code,
                    triggering_event, earning_rule, idempotency_key
                ON supplier_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'supplier_id', 'order_id', 'order_item_id', 'supplier_offer_id',
                    'supplier_offer_price_change_id', 'quantity', 'supplier_rate', 'gross_amount', 'currency_code',
                    'triggering_event', 'earning_rule', 'idempotency_key'
                );

            ALTER TABLE supplier_payable_reversals ALTER COLUMN order_return_item_id DROP NOT NULL;

            ALTER TABLE supplier_payable_reversals
                ADD CONSTRAINT supplier_payable_reversals_kind_known CHECK (
                    kind IN ('customer_return', 'not_approved', 'vendor_claim')
                ),
                ADD CONSTRAINT supplier_payable_reversals_return_names_its_line CHECK (
                    (kind = 'customer_return') = (order_return_item_id IS NOT NULL)
                ),
                ADD CONSTRAINT supplier_payable_reversals_not_approved_names_its_check CHECK (
                    kind <> 'not_approved' OR supplier_goods_receipt_id IS NOT NULL
                ),
                ADD CONSTRAINT supplier_payable_reversals_claim_is_by_staff CHECK (
                    kind <> 'vendor_claim' OR created_by IS NOT NULL
                );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_payable_reversals
                DROP CONSTRAINT supplier_payable_reversals_kind_known,
                DROP CONSTRAINT supplier_payable_reversals_return_names_its_line,
                DROP CONSTRAINT supplier_payable_reversals_not_approved_names_its_check,
                DROP CONSTRAINT supplier_payable_reversals_claim_is_by_staff;

            DROP TRIGGER supplier_payables_locked_columns ON supplier_payables;

            CREATE TRIGGER supplier_payables_locked_columns
                BEFORE UPDATE OF public_id, reference, supplier_id, order_id, order_item_id, supplier_offer_id,
                    supplier_offer_price_change_id, quantity, supplier_rate, gross_amount, currency_code,
                    triggering_event, idempotency_key
                ON supplier_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'supplier_id', 'order_id', 'order_item_id', 'supplier_offer_id',
                    'supplier_offer_price_change_id', 'quantity', 'supplier_rate', 'gross_amount', 'currency_code',
                    'triggering_event', 'idempotency_key'
                );

            ALTER TABLE supplier_payables
                DROP CONSTRAINT supplier_payables_eligible_is_earned,
                DROP CONSTRAINT supplier_payables_earning_rule_known;

            ALTER TABLE supplier_payables
                ADD CONSTRAINT supplier_payables_eligible_is_earned CHECK (
                    eligible_at IS NULL OR (delivered_at IS NOT NULL AND payment_settled_at IS NOT NULL)
                );
        SQL);

        Schema::table('supplier_payable_reversals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('supplier_goods_receipt_id');
            $table->dropColumn('kind');
        });

        Schema::table('supplier_payables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_goods_receipt_id');
            $table->dropColumn('earning_rule');
        });
    }
};
