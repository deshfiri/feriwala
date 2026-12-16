<?php

use App\Domain\Order\PartnerPayableRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a Partner owes Banij because a storefront sale came to less than the
 * product's wholesale price (D71, amends D40).
 *
 * - `partner_payables`: one per order, with what was owed, how much of it has
 *   been recovered and how much was undone. What it was raised for is never
 *   rewritten.
 * - `partner_payable_entries`: every amount taken for it, given back or let go,
 *   each with its wallet transaction. Append-only.
 * - The moment the rule starts is stamped here: a sale delivered before it is
 *   never charged, and stays with staff as it was.
 *
 * The database itself holds that no more is ever recovered than is owed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_payables', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 32)->unique();
            $table->foreignId('business_account_id')->constrained('business_accounts')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('status', 16);

            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('original_amount', 19, 2);
            $table->decimal('recovered_amount', 19, 2)->default('0.00');
            $table->decimal('reversed_amount', 19, 2)->default('0.00');

            // Each product sold below its wholesale price, as it was worked out.
            $table->jsonb('details');

            $table->timestamp('settled_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['business_account_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('partner_payable_entries', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('partner_payable_id')->constrained('partner_payables')->restrictOnDelete();
            $table->string('type', 16);
            $table->string('method', 16)->nullable();
            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('amount', 19, 2);
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->string('idempotency_key', 128)->unique();
            $table->timestamp('created_at');

            $table->index(['partner_payable_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE partner_payables
                ADD CONSTRAINT partner_payables_kind_known CHECK (kind IN ('wholesale_shortfall')),
                ADD CONSTRAINT partner_payables_status_known CHECK (status IN ('pending', 'partially_paid', 'paid', 'reversed')),
                ADD CONSTRAINT partner_payables_amounts CHECK (
                    original_amount > 0 AND recovered_amount >= 0 AND reversed_amount >= 0
                    AND recovered_amount + reversed_amount <= original_amount
                ),
                ADD CONSTRAINT partner_payables_status_matches CHECK (
                    (status = 'pending' AND recovered_amount = 0 AND reversed_amount < original_amount)
                    OR (status = 'partially_paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount < original_amount)
                    OR (status = 'paid' AND recovered_amount > 0 AND recovered_amount + reversed_amount = original_amount)
                    OR (status = 'reversed' AND reversed_amount = original_amount)
                );

            ALTER TABLE partner_payable_entries
                ADD CONSTRAINT partner_payable_entries_type_known CHECK (type IN ('recovered', 'returned', 'reversed')),
                ADD CONSTRAINT partner_payable_entries_amount_positive CHECK (amount > 0),
                -- Money that moved names the wallet transaction that moved it.
                ADD CONSTRAINT partner_payable_entries_money_is_traced CHECK (type = 'reversed' OR wallet_transaction_id IS NOT NULL);

            CREATE TRIGGER partner_payables_no_delete BEFORE DELETE ON partner_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER partner_payables_locked_columns
                BEFORE UPDATE OF public_id, reference, business_account_id, order_id, kind, currency_code, original_amount, details ON partner_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'business_account_id', 'order_id', 'kind', 'currency_code', 'original_amount', 'details'
                );
            CREATE TRIGGER partner_payable_entries_no_update BEFORE UPDATE ON partner_payable_entries
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER partner_payable_entries_no_delete BEFORE DELETE ON partner_payable_entries
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
        SQL);

        PartnerPayableRule::startAt(CarbonImmutable::now());
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_payable_entries');
        Schema::dropIfExists('partner_payables');
        DB::table('settings')->where('key', PartnerPayableRule::STARTS_AT)->delete();
    }
};
