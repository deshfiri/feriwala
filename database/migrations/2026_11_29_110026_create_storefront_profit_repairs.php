<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The repair of Storefront profits distributed under an older formula (D40,
 * amended 2026-11-29): `storefront-profit:repair-distributions`.
 *
 *   - `storefront_profit_repair_runs` — one row per `--apply` run: its options,
 *     the formula version it repairs to, its checkpoint (the last profit
 *     finished, so an interrupted run resumes rather than restarting) and its
 *     final counts. A dry run writes nothing, so it has no row.
 *   - `storefront_profit_repair_items` — one append-only row per profit per run:
 *     the frozen figures it was worked out from, the correct profit, what was
 *     already distributed, and what the run did. References, codes and amounts
 *     only; nothing about the customer.
 *
 * An item that moved money carries the correction's idempotency key,
 * `storefront-profit-formula-restatement:{order}:{version}`. The key is unique,
 * and so is (order, formula version) among items that moved money, so no
 * worker, retry or resumed run can correct the same order twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_profit_repair_runs', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('formula_version', 32);
            $table->string('status', 16);
            $table->jsonb('options');
            $table->unsignedBigInteger('checkpoint_profit_id')->nullable();
            $table->jsonb('counts')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('storefront_profit_repair_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storefront_profit_repair_run_id')->constrained(indexName: 'storefront_profit_repair_items_run_fk')->restrictOnDelete();
            $table->foreignId('partner_storefront_profit_id')->constrained(indexName: 'storefront_profit_repair_items_profit_fk')->restrictOnDelete();
            $table->foreignId('order_id')->constrained(indexName: 'storefront_profit_repair_items_order_fk')->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained(indexName: 'storefront_profit_repair_items_account_fk')->restrictOnDelete();
            $table->string('formula_version', 32);
            $table->string('classification', 24);
            $table->jsonb('reasons');
            $table->jsonb('figures');
            $table->char('currency_code', 3);
            $table->decimal('credited_amount', 19, 2)->default('0.00');
            $table->decimal('debited_amount', 19, 2)->default('0.00');
            $table->decimal('owed_amount', 19, 2)->default('0.00');
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->text('failure_message')->nullable();
            $table->timestamp('processed_at');

            $table->unique(['storefront_profit_repair_run_id', 'partner_storefront_profit_id'], 'storefront_profit_repair_items_run_profit_unique');
            $table->index(['classification'], 'storefront_profit_repair_items_classification');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE storefront_profit_repair_runs
                ADD CONSTRAINT storefront_profit_repair_runs_status_known CHECK (status IN ('running', 'completed', 'failed'));

            ALTER TABLE storefront_profit_repair_items
                ADD CONSTRAINT storefront_profit_repair_items_classification_known CHECK (
                    classification IN ('already_correct', 'over_credited', 'under_credited', 'unresolved', 'skipped', 'technical_failure')
                ),
                ADD CONSTRAINT storefront_profit_repair_items_amounts CHECK (
                    credited_amount >= 0 AND debited_amount >= 0 AND owed_amount >= 0
                ),
                ADD CONSTRAINT storefront_profit_repair_items_effect_keyed CHECK (
                    (idempotency_key IS NULL) = (credited_amount = 0 AND debited_amount = 0 AND owed_amount = 0)
                );

            CREATE UNIQUE INDEX storefront_profit_repair_items_once_per_version
                ON storefront_profit_repair_items (order_id, formula_version)
                WHERE idempotency_key IS NOT NULL;

            CREATE TRIGGER storefront_profit_repair_items_no_update
                BEFORE UPDATE ON storefront_profit_repair_items
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            CREATE TRIGGER storefront_profit_repair_items_no_delete
                BEFORE DELETE ON storefront_profit_repair_items
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_profit_repair_items');
        Schema::dropIfExists('storefront_profit_repair_runs');
    }
};
