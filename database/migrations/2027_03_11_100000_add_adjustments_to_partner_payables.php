<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff adjusting any payable (D125): raising it, lowering it, setting it to
 * nothing, or cancelling it for good.
 *
 * What a payable was first raised for still never changes. A raise is its own
 * figure (`increased_amount`); a lowering is let go of, or given back, as before.
 * Each adjustment is written once, with its reason, who made it, the figures it
 * moved and the key of the click that made it, so the same click never refunds
 * twice. A cancelled payable is final.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_payables', function (Blueprint $table): void {
            $table->decimal('increased_amount', 19, 2)->default('0.00')->after('original_amount');
        });

        Schema::create('partner_payable_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('partner_payable_id')->constrained('partner_payables')->restrictOnDelete();
            $table->string('kind', 16);
            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('amount_before', 19, 2);
            $table->decimal('amount_after', 19, 2);
            $table->decimal('paid_before', 19, 2);
            $table->decimal('increased', 19, 2)->default('0.00');
            $table->decimal('let_go', 19, 2)->default('0.00');
            $table->decimal('refunded', 19, 2)->default('0.00');
            $table->text('reason');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 128)->unique();
            $table->timestamp('created_at');

            $table->index(['partner_payable_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE partner_payables
                DROP CONSTRAINT partner_payables_status_known,
                ADD CONSTRAINT partner_payables_status_known CHECK (status IN ('pending', 'partially_paid', 'paid', 'reversed', 'cancelled')),
                DROP CONSTRAINT partner_payables_amounts,
                ADD CONSTRAINT partner_payables_amounts CHECK (
                    original_amount > 0 AND increased_amount >= 0 AND recovered_amount >= 0 AND reversed_amount >= 0
                    AND recovered_amount + reversed_amount <= original_amount + increased_amount
                ),
                DROP CONSTRAINT partner_payables_status_matches,
                ADD CONSTRAINT partner_payables_status_matches CHECK (
                    (status = 'pending' AND recovered_amount = 0 AND reversed_amount < original_amount + increased_amount)
                    OR (status = 'partially_paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount < original_amount + increased_amount)
                    OR (status = 'paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount = original_amount + increased_amount)
                    OR (status IN ('reversed', 'cancelled') AND reversed_amount = original_amount + increased_amount)
                );

            ALTER TABLE partner_payable_entries
                DROP CONSTRAINT partner_payable_entries_type_known,
                ADD CONSTRAINT partner_payable_entries_type_known CHECK (type IN ('recovered', 'returned', 'reversed', 'increased')),
                DROP CONSTRAINT partner_payable_entries_money_is_traced,
                ADD CONSTRAINT partner_payable_entries_money_is_traced CHECK (type IN ('reversed', 'increased') OR wallet_transaction_id IS NOT NULL);

            ALTER TABLE partner_payable_adjustments
                ADD CONSTRAINT partner_payable_adjustments_kind_known CHECK (kind IN ('adjust', 'cancel')),
                ADD CONSTRAINT partner_payable_adjustments_amounts CHECK (
                    amount_before >= 0 AND amount_after >= 0 AND paid_before >= 0
                    AND increased >= 0 AND let_go >= 0 AND refunded >= 0
                    AND refunded <= paid_before
                    AND amount_after = amount_before + increased - let_go - refunded
                );

            CREATE TRIGGER partner_payable_adjustments_no_update BEFORE UPDATE ON partner_payable_adjustments
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER partner_payable_adjustments_no_delete BEFORE DELETE ON partner_payable_adjustments
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_payable_adjustments');

        DB::unprepared(<<<'SQL'
            ALTER TABLE partner_payable_entries
                DROP CONSTRAINT partner_payable_entries_money_is_traced,
                ADD CONSTRAINT partner_payable_entries_money_is_traced CHECK (type = 'reversed' OR wallet_transaction_id IS NOT NULL),
                DROP CONSTRAINT partner_payable_entries_type_known,
                ADD CONSTRAINT partner_payable_entries_type_known CHECK (type IN ('recovered', 'returned', 'reversed'));

            ALTER TABLE partner_payables
                DROP CONSTRAINT partner_payables_status_matches,
                ADD CONSTRAINT partner_payables_status_matches CHECK (
                    (status = 'pending' AND recovered_amount = 0 AND reversed_amount < original_amount)
                    OR (status = 'partially_paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount < original_amount)
                    OR (status = 'paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount = original_amount)
                    OR (status = 'reversed' AND reversed_amount = original_amount)
                ),
                DROP CONSTRAINT partner_payables_amounts,
                ADD CONSTRAINT partner_payables_amounts CHECK (
                    original_amount > 0 AND recovered_amount >= 0 AND reversed_amount >= 0
                    AND recovered_amount + reversed_amount <= original_amount
                ),
                DROP CONSTRAINT partner_payables_status_known,
                ADD CONSTRAINT partner_payables_status_known CHECK (status IN ('pending', 'partially_paid', 'paid', 'reversed'));
        SQL);

        Schema::table('partner_payables', function (Blueprint $table): void {
            $table->dropColumn('increased_amount');
        });
    }
};
