<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Platform fee on wholesale buying (D140): part of what the order comes to, worked
 * out on its products after their discount, and paid with them.
 *
 *   - `orders.platform_fee`: what it comes to on a wholesale order now. Once the order
 *     is paid it changes only with the order's next applied revision, like every other
 *     part of its total (D38, D71).
 *   - `platform_fees` holds the rate each order was placed at, also when that was
 *     nothing, so a later change is worked out at the order's own rate. How a wholesale
 *     order is paid makes no difference to its fee: its row names no payment method.
 *   - `refund_requests` says how much of a refund is the fee, whose it is, and on what
 *     products: that part is recorded as given back when the refund is paid.
 *
 * It starts switched off, at 0%, until Banij sets it. An order placed before this has no
 * row in `platform_fees` and never gets a fee once it is paid.
 */
return new class extends Migration
{
    private const REVISABLE_COLUMNS = [
        'customer', 'billing_address', 'shipping_address',
        'subtotal', 'discount', 'delivery',
        'delivery_area', 'delivery_district_id', 'delivery_fee_rule_id', 'delivery_tax', 'delivery_tax_mode',
        'tax', 'tax_included', 'cod_fee', 'total', 'coupon_code',
        'extra_charge', 'extra_charge_label',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE orders
                ADD COLUMN platform_fee numeric(19, 2) NOT NULL DEFAULT 0.00,
                ADD CONSTRAINT orders_platform_fee_only_on_wholesale CHECK (
                    platform_fee = 0 OR (platform_fee > 0 AND source = 'erp_wholesale')
                ),
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee + payment_fee + extra_charge + platform_fee
                );

            ALTER TABLE refund_requests
                ADD COLUMN platform_fee_id bigint NULL,
                ADD COLUMN platform_fee_amount numeric(19, 2) NULL,
                ADD COLUMN platform_fee_base_amount numeric(19, 2) NULL,
                ADD CONSTRAINT refund_requests_platform_fee_id_foreign FOREIGN KEY (platform_fee_id) REFERENCES platform_fees (id) ON DELETE RESTRICT,
                -- All three or none, and never more of the fee than the refund gives back.
                ADD CONSTRAINT refund_requests_platform_fee_part CHECK (
                    (platform_fee_id IS NULL AND platform_fee_amount IS NULL AND platform_fee_base_amount IS NULL)
                    OR (
                        platform_fee_id IS NOT NULL AND platform_fee_amount IS NOT NULL AND platform_fee_base_amount IS NOT NULL
                        AND platform_fee_amount > 0 AND platform_fee_amount <= amount AND platform_fee_base_amount >= 0
                    )
                );

            CREATE INDEX refund_requests_platform_fee_id_index ON refund_requests (platform_fee_id) WHERE platform_fee_id IS NOT NULL;

            ALTER TABLE platform_fees
                DROP CONSTRAINT platform_fees_category_known,
                ADD CONSTRAINT platform_fees_category_known CHECK (category IN ('partner_cod', 'partner_online', 'wholesale', 'vendor')),
                DROP CONSTRAINT platform_fees_one_owner,
                ADD CONSTRAINT platform_fees_one_owner CHECK (
                    (
                        category = 'vendor'
                        AND supplier_payable_id IS NOT NULL AND supplier_id IS NOT NULL
                        AND order_id IS NULL AND business_account_id IS NULL
                        AND payment_method IS NULL AND other_category IS NULL
                    ) OR (
                        category = 'wholesale'
                        AND supplier_payable_id IS NULL AND supplier_id IS NULL
                        AND order_id IS NOT NULL AND business_account_id IS NOT NULL
                        AND payment_method IS NULL AND other_category IS NULL
                    ) OR (
                        category IN ('partner_cod', 'partner_online')
                        AND supplier_payable_id IS NULL AND supplier_id IS NULL
                        AND order_id IS NOT NULL AND business_account_id IS NOT NULL
                        AND payment_method IS NOT NULL
                    )
                );

            ALTER TABLE platform_fee_entries
                DROP CONSTRAINT platform_fee_entries_category_known,
                ADD CONSTRAINT platform_fee_entries_category_known CHECK (category IN ('partner_cod', 'partner_online', 'wholesale', 'vendor'));

            ALTER TABLE platform_fee_rates
                DROP CONSTRAINT platform_fee_rates_category_known,
                ADD CONSTRAINT platform_fee_rates_category_known CHECK (category IN ('partner_cod', 'partner_online', 'wholesale', 'vendor'));
        SQL);

        $this->followRevision([...self::REVISABLE_COLUMNS, 'platform_fee']);

        DB::table('platform_fee_rates')->insert([
            'category' => 'wholesale',
            'version' => 1,
            'is_enabled' => false,
            'percent' => '0.00',
            'changed_by' => null,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Only while no order has been placed at a rate: the fee is part of what those orders
     * come to, and what was taken of it is a record of money.
     */
    public function down(): void
    {
        if (DB::table('platform_fees')->where('category', 'wholesale')->where('percent', '>', 0)->exists()) {
            throw new RuntimeException('Wholesale orders have been placed with a Platform fee; it cannot be taken out of them by a rollback.');
        }

        $this->followRevision(self::REVISABLE_COLUMNS);

        DB::unprepared(<<<'SQL'
            ALTER TABLE refund_requests
                DROP CONSTRAINT refund_requests_platform_fee_part,
                DROP COLUMN platform_fee_id,
                DROP COLUMN platform_fee_amount,
                DROP COLUMN platform_fee_base_amount;

            ALTER TABLE platform_fees DISABLE TRIGGER platform_fees_no_delete;
            ALTER TABLE platform_fee_rates DISABLE TRIGGER platform_fee_rates_no_delete;

            DELETE FROM platform_fees WHERE category = 'wholesale';
            DELETE FROM platform_fee_rates WHERE category = 'wholesale';

            ALTER TABLE platform_fees ENABLE TRIGGER platform_fees_no_delete;
            ALTER TABLE platform_fee_rates ENABLE TRIGGER platform_fee_rates_no_delete;

            ALTER TABLE platform_fee_rates
                DROP CONSTRAINT platform_fee_rates_category_known,
                ADD CONSTRAINT platform_fee_rates_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor'));

            ALTER TABLE platform_fee_entries
                DROP CONSTRAINT platform_fee_entries_category_known,
                ADD CONSTRAINT platform_fee_entries_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor'));

            ALTER TABLE platform_fees
                DROP CONSTRAINT platform_fees_category_known,
                ADD CONSTRAINT platform_fees_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor')),
                DROP CONSTRAINT platform_fees_one_owner,
                ADD CONSTRAINT platform_fees_one_owner CHECK (
                    (
                        category = 'vendor'
                        AND supplier_payable_id IS NOT NULL AND supplier_id IS NOT NULL
                        AND order_id IS NULL AND business_account_id IS NULL
                        AND payment_method IS NULL AND other_category IS NULL
                    ) OR (
                        category <> 'vendor'
                        AND supplier_payable_id IS NULL AND supplier_id IS NULL
                        AND order_id IS NOT NULL AND business_account_id IS NOT NULL
                        AND payment_method IS NOT NULL
                    )
                );

            ALTER TABLE orders
                DROP CONSTRAINT orders_total_adds_up,
                ADD CONSTRAINT orders_total_adds_up CHECK (
                    total = subtotal - discount + delivery + tax + cod_fee + payment_fee + extra_charge
                ),
                DROP CONSTRAINT orders_platform_fee_only_on_wholesale,
                DROP COLUMN platform_fee;
        SQL);
    }

    /**
     * The columns that change only through the order's next applied revision (D38),
     * checked column by column by the trigger's own function.
     *
     * @param  list<string>  $columns
     */
    private function followRevision(array $columns): void
    {
        $watched = implode(', ', [...$columns, 'revision_number']);
        $arguments = implode(', ', array_map(fn (string $column): string => "'{$column}'", $columns));

        DB::connection()->getPdo()->exec(<<<SQL
            DROP TRIGGER orders_revisable_columns_follow_revision ON orders;
            CREATE TRIGGER orders_revisable_columns_follow_revision
                BEFORE UPDATE OF {$watched} ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_revision_is_applied({$arguments});
        SQL);
    }
};
