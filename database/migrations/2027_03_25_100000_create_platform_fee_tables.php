<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Platform fee (D140), which replaces the COD fee on every order not yet paid.
 *
 * Three tables, all append-only in the database:
 *
 *   - `platform_fee_rates`: every rate each fee has had, with who set it and
 *     when. The highest version of a category is the one in force.
 *   - `platform_fees`: what one order was paid under. Its rate, the rate of the
 *     other payment method, and what the fee came to that day. An order with no
 *     row is still awaiting payment, at the rate in force, or was paid before this
 *     and stays under the COD fee, for good.
 *   - `platform_fee_entries`: every fee taken and every fee given back, each
 *     naming what it came from.
 *
 * Partner Selling paid on delivery starts at today's COD fee; paid online starts
 * off, at 0%. The COD fee's own setting stays where it is: exchanges of orders paid
 * before today, and older vendor payables, still read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_fee_rates', function (Blueprint $table) {
            $table->id();
            $table->string('category', 30);
            $table->unsignedInteger('version');
            $table->boolean('is_enabled');
            $table->decimal('percent', 5, 2);
            // Null for the rates each fee started at, which nobody set.
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->unique(['category', 'version']);
        });

        Schema::create('platform_fees', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->string('category', 30);
            $table->string('payment_method', 20);

            // The rate the order was paid under: zero when the fee was off.
            $table->decimal('percent', 5, 2);
            $table->unsignedInteger('rate_version');

            // What the other payment method's rate was that day.
            $table->string('other_category', 30)->nullable();
            $table->decimal('other_percent', 5, 2)->nullable();
            $table->unsignedInteger('other_rate_version')->nullable();

            // What it came to when the order was paid. What it comes to later
            // follows the products and is worked out from them.
            $table->char('currency_code', 3);
            $table->decimal('base_amount', 19, 2);
            $table->decimal('amount', 19, 2);
            $table->timestamp('created_at');

            $table->index(['business_account_id', 'created_at']);
            $table->index(['category', 'created_at']);
        });

        Schema::create('platform_fee_entries', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('platform_fee_id')->constrained()->restrictOnDelete();
            $table->string('category', 30);
            // `sale`, or `exchange:` and the case, whose difference is settled on its own.
            $table->string('track', 60);
            $table->string('type', 20);
            $table->string('cause', 40);
            $table->char('currency_code', 3);
            $table->decimal('percent', 5, 2);
            $table->decimal('base_amount', 19, 2);
            $table->decimal('amount', 19, 2);
            $table->nullableMorphs('subject');
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 191)->unique();
            $table->timestamp('created_at');

            $table->index(['platform_fee_id', 'track']);
            $table->index(['category', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_fee_rates
                ADD CONSTRAINT platform_fee_rates_category_known CHECK (category IN ('partner_cod', 'partner_online')),
                ADD CONSTRAINT platform_fee_rates_percent_range CHECK (percent >= 0 AND percent <= 100),
                ADD CONSTRAINT platform_fee_rates_version_positive CHECK (version >= 1);

            ALTER TABLE platform_fees
                ADD CONSTRAINT platform_fees_category_known CHECK (category IN ('partner_cod', 'partner_online')),
                ADD CONSTRAINT platform_fees_payment_method_known CHECK (payment_method IN ('cod', 'online')),
                ADD CONSTRAINT platform_fees_percent_range CHECK (
                    percent >= 0 AND percent <= 100
                    AND (other_percent IS NULL OR (other_percent >= 0 AND other_percent <= 100))
                ),
                ADD CONSTRAINT platform_fees_other_rate_is_whole CHECK (
                    (other_category IS NULL) = (other_percent IS NULL)
                    AND (other_category IS NULL) = (other_rate_version IS NULL)
                ),
                ADD CONSTRAINT platform_fees_amounts_not_negative CHECK (base_amount >= 0 AND amount >= 0);

            ALTER TABLE platform_fee_entries
                ADD CONSTRAINT platform_fee_entries_category_known CHECK (category IN ('partner_cod', 'partner_online')),
                ADD CONSTRAINT platform_fee_entries_type_known CHECK (type IN ('collected', 'refunded')),
                ADD CONSTRAINT platform_fee_entries_percent_range CHECK (percent >= 0 AND percent <= 100),
                ADD CONSTRAINT platform_fee_entries_amounts CHECK (amount > 0 AND base_amount >= 0);

            CREATE TRIGGER platform_fee_rates_no_update
                BEFORE UPDATE ON platform_fee_rates
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER platform_fee_rates_no_delete
                BEFORE DELETE ON platform_fee_rates
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER platform_fees_no_update
                BEFORE UPDATE ON platform_fees
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER platform_fees_no_delete
                BEFORE DELETE ON platform_fees
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER platform_fee_entries_no_update
                BEFORE UPDATE ON platform_fee_entries
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
            CREATE TRIGGER platform_fee_entries_no_delete
                BEFORE DELETE ON platform_fee_entries
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
        SQL);

        $now = CarbonImmutable::now();

        DB::table('platform_fee_rates')->insert([
            ['category' => 'partner_cod', 'version' => 1, 'is_enabled' => true, 'percent' => $this->codFeePercent(), 'changed_by' => null, 'created_at' => $now],
            ['category' => 'partner_online', 'version' => 1, 'is_enabled' => false, 'percent' => '0.00', 'changed_by' => null, 'created_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_fee_entries');
        Schema::dropIfExists('platform_fees');
        Schema::dropIfExists('platform_fee_rates');
    }

    /** The COD fee as it is set today; 1%, its default, when nobody set one. */
    private function codFeePercent(): string
    {
        $percent = DB::table('settings')->where('key', 'delivery.success_fee_percent')->value('value');

        return is_string($percent) && is_numeric($percent) && preg_match('/^\d{1,3}(\.\d+)?$/', $percent) === 1 && bccomp($percent, '100', 2) <= 0
            ? bcadd($percent, '0', 2)
            : '1.00';
    }
};
