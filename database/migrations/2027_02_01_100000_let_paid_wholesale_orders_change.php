<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A paid wholesale order may change until it is sent (D71, amends D34, D38 and
 * D68): its products, quantities, prices, discount, delivery charge and one
 * additional charge, the difference taken from or given back to the business's
 * wallet in the same transaction.
 *
 * - `orders.extra_charge` and `extra_charge_label`: an additional charge staff
 *   put on the order, part of its total and revisable like the rest of it.
 * - `order_revisions.made_by`: whether Banij's staff or the business made the
 *   change. Null on revisions from before it was recorded.
 * - Three more ways a revision's money may have moved: the wallet charged, the
 *   wallet refunded, or paid online.
 * - `wholesale_change_requests`: a change the business asked for that its wallet
 *   could not cover yet, kept as asked while it adds money or pays online.
 *   Nothing on the order moves until it is applied, which checks everything
 *   again.
 *
 * Additive: no order, revision or payment is rewritten here.
 */
return new class extends Migration
{
    private const REVISABLE_COLUMNS = [
        'customer', 'billing_address', 'shipping_address',
        'subtotal', 'discount', 'delivery',
        'delivery_area', 'delivery_district_id', 'delivery_fee_rule_id', 'delivery_tax', 'delivery_tax_mode',
        'tax', 'tax_included', 'cod_fee', 'total', 'coupon_code',
    ];

    private const EXTRA_COLUMNS = ['extra_charge', 'extra_charge_label'];

    private const CONSEQUENCES = ['none', 'payment_amount_updated', 'cod_amount_updated', 'balance_due', 'refund_due'];

    private const NEW_CONSEQUENCES = ['wallet_charged', 'wallet_refunded', 'paid_online'];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('extra_charge', 19, 2)->default('0.00')->after('payment_fee');
            $table->string('extra_charge_label', 80)->nullable()->after('extra_charge');
        });

        Schema::table('order_revisions', function (Blueprint $table): void {
            $table->string('made_by', 16)->nullable()->after('applied_by');
        });

        Schema::create('wholesale_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained('business_accounts')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();

            // The order as the business saw it, and what it asked for.
            $table->unsignedInteger('base_revision');
            $table->jsonb('request');
            $table->text('reason');

            $table->char('currency_code', 3)->default('BDT');
            $table->decimal('total_before', 19, 2);
            $table->decimal('total_after', 19, 2);
            $table->decimal('amount_due', 19, 2);
            // How it is being paid: part from the wallet, the rest online.
            $table->decimal('wallet_amount', 19, 2)->default('0.00');
            $table->decimal('online_amount', 19, 2)->default('0.00');

            $table->string('method', 16);
            $table->string('status', 24);
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('wallet_claim_id')->nullable()->constrained('wallet_transactions')->restrictOnDelete();
            $table->foreignId('order_revision_id')->nullable()->constrained('order_revisions')->restrictOnDelete();

            $table->string('idempotency_key', 128)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('closed_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        $revisable = [...self::REVISABLE_COLUMNS, ...self::EXTRA_COLUMNS];
        $this->followRevision($revisable);
        $consequences = $this->quoted([...self::CONSEQUENCES, ...self::NEW_CONSEQUENCES]);

        DB::connection()->getPdo()->exec(<<<SQL
            ALTER TABLE orders
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee + payment_fee + extra_charge
                ),
                ADD CONSTRAINT orders_extra_charge_not_negative CHECK (extra_charge >= 0),
                ADD CONSTRAINT orders_extra_charge_named CHECK (
                    extra_charge = 0 OR char_length(btrim(COALESCE(extra_charge_label, ''))) > 0
                );

            ALTER TABLE order_revisions
                ADD CONSTRAINT order_revisions_made_by_known CHECK (made_by IS NULL OR made_by IN ('staff', 'partner')),
                DROP CONSTRAINT order_revisions_payment_consequence_known,
                ADD CONSTRAINT order_revisions_payment_consequence_known CHECK (payment_consequence IN ({$consequences}));

            ALTER TABLE wholesale_change_requests
                ADD CONSTRAINT wholesale_change_requests_method_known CHECK (method IN ('top_up', 'online', 'wallet_online')),
                ADD CONSTRAINT wholesale_change_requests_status_known CHECK (status IN (
                    'saved', 'awaiting_payment', 'applied', 'cancelled', 'expired', 'refunded'
                )),
                ADD CONSTRAINT wholesale_change_requests_amounts CHECK (
                    total_before >= 0 AND total_after >= 0 AND amount_due > 0
                    AND wallet_amount >= 0 AND online_amount >= 0
                    AND (method = 'top_up' OR wallet_amount + online_amount = amount_due)
                ),
                ADD CONSTRAINT wholesale_change_requests_applied_is_recorded CHECK (
                    status <> 'applied' OR order_revision_id IS NOT NULL
                );

            -- One change at a time waits on an order.
            CREATE UNIQUE INDEX wholesale_change_requests_one_open_per_order
                ON wholesale_change_requests (order_id) WHERE status IN ('saved', 'awaiting_payment');

            CREATE TRIGGER wholesale_change_requests_no_delete BEFORE DELETE ON wholesale_change_requests
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            -- What was asked and what it would cost are never rewritten.
            CREATE TRIGGER wholesale_change_requests_locked_columns
                BEFORE UPDATE OF public_id, order_id, business_account_id, requested_by, base_revision, request, reason,
                    total_before, total_after, amount_due, wallet_amount, online_amount, method, idempotency_key
                ON wholesale_change_requests
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'order_id', 'business_account_id', 'requested_by', 'base_revision', 'request', 'reason',
                    'total_before', 'total_after', 'amount_due', 'wallet_amount', 'online_amount', 'method', 'idempotency_key'
                );
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('wholesale_change_requests');

        $this->followRevision(self::REVISABLE_COLUMNS);
        $consequences = $this->quoted(self::CONSEQUENCES);

        DB::connection()->getPdo()->exec(<<<SQL
            ALTER TABLE order_revisions
                DROP CONSTRAINT IF EXISTS order_revisions_made_by_known,
                DROP CONSTRAINT order_revisions_payment_consequence_known,
                ADD CONSTRAINT order_revisions_payment_consequence_known CHECK (payment_consequence IN ({$consequences}));

            ALTER TABLE orders
                DROP CONSTRAINT IF EXISTS orders_extra_charge_named,
                DROP CONSTRAINT IF EXISTS orders_extra_charge_not_negative,
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee + payment_fee
                );
        SQL);

        Schema::table('order_revisions', function (Blueprint $table): void {
            $table->dropColumn('made_by');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['extra_charge', 'extra_charge_label']);
        });
    }

    /**
     * The columns that change only through the order's next applied revision
     * (D38), checked column by column by the trigger's own function.
     *
     * @param  list<string>  $columns
     */
    private function followRevision(array $columns): void
    {
        $watched = implode(', ', [...$columns, 'revision_number']);
        $arguments = $this->quoted($columns);

        DB::connection()->getPdo()->exec(<<<SQL
            DROP TRIGGER orders_revisable_columns_follow_revision ON orders;
            CREATE TRIGGER orders_revisable_columns_follow_revision
                BEFORE UPDATE OF {$watched} ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_revision_is_applied({$arguments});
        SQL);
    }

    /**
     * @param  list<string>  $values
     */
    private function quoted(array $values): string
    {
        return implode(', ', array_map(fn (string $value) => "'{$value}'", $values));
    }
};
