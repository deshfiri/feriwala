<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Delivery outcomes and the charges they raise (D55).
 *
 * `order_delivery_outcomes` is what staff confirmed about a shipped order: the
 * outcome, what the courier actually collected, what the customer accepted and
 * who bears what it cost. Append-only: a correction is a new revision of the
 * same order, which replaces the one before it.
 *
 * `order_delivery_charges` is the accounting record of those costs, one row per
 * party and kind. A Partner's charge is also a wallet debit, or outstanding when
 * the wallet cannot cover it. Banij's is recorded only. A customer's or a
 * courier's is recoverable from them and never taken from the Partner. A
 * mistake is answered by a reversal row; nothing is edited or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_delivery_outcomes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('supersedes_id')->nullable()->constrained('order_delivery_outcomes')->restrictOnDelete();

            $table->string('outcome', 32);
            $table->string('delivery_status_before', 32);
            $table->string('delivery_status_after', 32);
            // 'cod' or 'online', as the order was paid when this was recorded.
            $table->string('payment_method', 8);
            $table->char('currency_code', 3)->default('BDT');

            $table->decimal('original_cod_amount', 19, 2)->default(0);
            $table->decimal('collected_cod_amount', 19, 2)->nullable();
            $table->decimal('cod_adjustment_amount', 19, 2)->default(0);
            $table->text('adjustment_reason')->nullable();

            $table->decimal('original_delivery_charge', 19, 2)->default(0);
            $table->decimal('delivery_charge_collected', 19, 2)->nullable();

            $table->string('product_acceptance', 16)->nullable();
            $table->string('return_status', 16)->default('not_applicable');
            $table->decimal('return_charge_percent', 5, 2)->nullable();
            $table->decimal('return_charge_amount', 19, 2)->default(0);

            $table->string('responsibility', 16)->nullable();
            // Shared responsibility: each party's part, exact, adding up to the total.
            $table->jsonb('responsibility_split')->nullable();

            $table->string('courier_reference', 120)->nullable();
            $table->text('remarks')->nullable();
            $table->string('evidence_path')->nullable();

            $table->string('source', 16)->default('staff');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->unique(['order_id', 'revision']);
        });

        Schema::create('order_delivery_charges', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('order_delivery_outcome_id')->nullable()->constrained('order_delivery_outcomes')->restrictOnDelete();
            // The Partner whose order it is, whoever bears the charge.
            $table->foreignId('business_account_id')->constrained('business_accounts')->restrictOnDelete();

            $table->string('kind', 24);
            $table->string('entry_type', 12)->default('charge');
            $table->foreignId('reverses_charge_id')->nullable()->constrained('order_delivery_charges')->restrictOnDelete();

            $table->string('party', 16);
            $table->decimal('amount', 19, 2);
            $table->char('currency_code', 3)->default('BDT');

            // recorded: Banij accounting · posted: debited from the Partner ·
            // outstanding: owed by the Partner · settled: owed, later collected ·
            // recoverable: owed by the customer or courier · recovered: they paid ·
            // reversed: answered by a reversal row.
            $table->string('status', 16);

            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->restrictOnDelete();
            $table->text('reason');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 160)->unique();
            $table->timestamp('posted_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'id']);
            $table->index(['business_account_id', 'status']);
            $table->index(['status', 'posted_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_delivery_outcomes
                ADD CONSTRAINT order_delivery_outcomes_outcome_known CHECK (
                    outcome IN ('shipped', 'in_transit', 'delivered', 'partially_delivered', 'delivery_charge_collected',
                                'return_in_progress', 'returned', 'cancelled', 'failed_delivery')
                ),
                ADD CONSTRAINT order_delivery_outcomes_payment_method_known CHECK (payment_method IN ('cod', 'online')),
                ADD CONSTRAINT order_delivery_outcomes_acceptance_known CHECK (
                    product_acceptance IS NULL OR product_acceptance IN ('accepted', 'refused')
                ),
                ADD CONSTRAINT order_delivery_outcomes_return_status_known CHECK (
                    return_status IN ('not_applicable', 'pending', 'confirmed')
                ),
                ADD CONSTRAINT order_delivery_outcomes_responsibility_known CHECK (
                    responsibility IS NULL OR responsibility IN ('partner', 'banij', 'customer', 'courier', 'shared')
                ),
                ADD CONSTRAINT order_delivery_outcomes_source_known CHECK (source IN ('staff', 'courier')),
                ADD CONSTRAINT order_delivery_outcomes_amounts_not_negative CHECK (
                    original_cod_amount >= 0 AND (collected_cod_amount IS NULL OR collected_cod_amount >= 0)
                    AND cod_adjustment_amount >= 0 AND original_delivery_charge >= 0
                    AND (delivery_charge_collected IS NULL OR delivery_charge_collected >= 0)
                    AND return_charge_amount >= 0
                ),
                ADD CONSTRAINT order_delivery_outcomes_return_percent_in_range CHECK (
                    return_charge_percent IS NULL OR (return_charge_percent >= 0 AND return_charge_percent <= 100)
                ),
                -- An order paid online collects nothing at the door.
                ADD CONSTRAINT order_delivery_outcomes_online_collects_no_cod CHECK (
                    payment_method = 'cod' OR (original_cod_amount = 0 AND COALESCE(collected_cod_amount, 0) = 0 AND cod_adjustment_amount = 0)
                ),
                -- An adjustment always says why.
                ADD CONSTRAINT order_delivery_outcomes_adjustment_has_reason CHECK (
                    cod_adjustment_amount = 0 OR length(btrim(COALESCE(adjustment_reason, ''))) > 0
                ),
                ADD CONSTRAINT order_delivery_outcomes_currency_is_iso CHECK (currency_code ~ '^[A-Z]{3}$');

            CREATE TRIGGER order_delivery_outcomes_no_update
                BEFORE UPDATE ON order_delivery_outcomes
                FOR EACH ROW EXECUTE FUNCTION feriwala_status_history_is_append_only();
            CREATE TRIGGER order_delivery_outcomes_no_delete
                BEFORE DELETE ON order_delivery_outcomes
                FOR EACH ROW EXECUTE FUNCTION feriwala_status_history_is_append_only();

            ALTER TABLE order_delivery_charges
                ADD CONSTRAINT order_delivery_charges_kind_known CHECK (
                    kind IN ('delivery_shortfall', 'return_charge', 'cod_shortfall')
                ),
                ADD CONSTRAINT order_delivery_charges_entry_type_known CHECK (entry_type IN ('charge', 'reversal')),
                ADD CONSTRAINT order_delivery_charges_party_known CHECK (party IN ('partner', 'banij', 'customer', 'courier')),
                ADD CONSTRAINT order_delivery_charges_status_known CHECK (
                    status IN ('recorded', 'posted', 'outstanding', 'settled', 'recoverable', 'recovered', 'reversed')
                ),
                ADD CONSTRAINT order_delivery_charges_amount_is_positive CHECK (amount > 0),
                ADD CONSTRAINT order_delivery_charges_currency_is_iso CHECK (currency_code ~ '^[A-Z]{3}$'),
                ADD CONSTRAINT order_delivery_charges_reason_present CHECK (length(btrim(reason)) > 0),
                ADD CONSTRAINT order_delivery_charges_reversal_points_at_a_charge CHECK (
                    (entry_type = 'reversal') = (reverses_charge_id IS NOT NULL)
                ),
                -- Only the Partner has a wallet here; the others never move one.
                ADD CONSTRAINT order_delivery_charges_wallet_only_for_partner CHECK (
                    party = 'partner' OR wallet_transaction_id IS NULL
                ),
                ADD CONSTRAINT order_delivery_charges_wallet_matches_status CHECK (
                    entry_type = 'reversal'
                    OR (status IN ('posted', 'settled') AND wallet_transaction_id IS NOT NULL)
                    OR (status NOT IN ('posted', 'settled'))
                ),
                ADD CONSTRAINT order_delivery_charges_status_fits_party CHECK (
                    status = 'reversed'
                    OR (party = 'partner' AND status IN ('posted', 'outstanding', 'settled', 'recorded'))
                    OR (party = 'banij' AND status = 'recorded')
                    OR (party IN ('customer', 'courier') AND status IN ('recoverable', 'recovered', 'recorded'))
                );

            CREATE TRIGGER order_delivery_charges_locked_columns
                BEFORE UPDATE OF public_id, order_id, order_delivery_outcome_id, business_account_id, kind, entry_type,
                                 reverses_charge_id, party, amount, currency_code, reason, idempotency_key
                ON order_delivery_charges
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'order_id', 'order_delivery_outcome_id', 'business_account_id', 'kind', 'entry_type',
                    'reverses_charge_id', 'party', 'amount', 'currency_code', 'reason', 'idempotency_key'
                );

            CREATE TRIGGER order_delivery_charges_no_delete
                BEFORE DELETE ON order_delivery_charges
                FOR EACH ROW EXECUTE FUNCTION feriwala_return_records_are_never_deleted();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_delivery_charges_no_delete ON order_delivery_charges;
            DROP TRIGGER IF EXISTS order_delivery_charges_locked_columns ON order_delivery_charges;
            DROP TRIGGER IF EXISTS order_delivery_outcomes_no_delete ON order_delivery_outcomes;
            DROP TRIGGER IF EXISTS order_delivery_outcomes_no_update ON order_delivery_outcomes;
        SQL);

        Schema::dropIfExists('order_delivery_charges');
        Schema::dropIfExists('order_delivery_outcomes');
    }
};
