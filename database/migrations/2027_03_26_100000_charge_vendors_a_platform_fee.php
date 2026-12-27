<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Platform fee on what Banij pays its vendors (D140).
 *
 * A vendor's fee is kept in the same tables as every other: `platform_fees` holds
 * what one **payable** was paid under, where it holds an order for Partner Selling,
 * and an entry of it names the vendor's own wallet entry. The database keeps the two
 * kinds apart: a row belongs to an order or to a payable, never to both.
 *
 * It starts switched off, at 0%, until Banij sets it. A payable already paid has no
 * fee and never gets one; one still waiting to be paid follows the rate in force.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_fees
                ALTER COLUMN order_id DROP NOT NULL,
                ALTER COLUMN business_account_id DROP NOT NULL,
                ALTER COLUMN payment_method DROP NOT NULL,
                ADD COLUMN supplier_payable_id bigint NULL,
                ADD COLUMN supplier_id bigint NULL,
                ADD CONSTRAINT platform_fees_supplier_payable_id_unique UNIQUE (supplier_payable_id),
                ADD CONSTRAINT platform_fees_supplier_payable_id_foreign FOREIGN KEY (supplier_payable_id) REFERENCES supplier_payables (id) ON DELETE RESTRICT,
                ADD CONSTRAINT platform_fees_supplier_id_foreign FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE RESTRICT,
                DROP CONSTRAINT platform_fees_category_known,
                ADD CONSTRAINT platform_fees_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor')),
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

            CREATE INDEX platform_fees_supplier_id_created_at_index ON platform_fees (supplier_id, created_at);

            ALTER TABLE platform_fee_entries
                ADD COLUMN supplier_ledger_entry_id bigint NULL,
                ADD CONSTRAINT platform_fee_entries_supplier_ledger_entry_id_unique UNIQUE (supplier_ledger_entry_id),
                ADD CONSTRAINT platform_fee_entries_supplier_ledger_entry_id_foreign FOREIGN KEY (supplier_ledger_entry_id) REFERENCES supplier_ledger_entries (id) ON DELETE RESTRICT,
                DROP CONSTRAINT platform_fee_entries_category_known,
                ADD CONSTRAINT platform_fee_entries_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor')),
                -- A vendor's fee always moves money in the vendor's own wallet, and in no other.
                ADD CONSTRAINT platform_fee_entries_one_wallet CHECK (
                    (category = 'vendor') = (supplier_ledger_entry_id IS NOT NULL)
                    AND (category <> 'vendor' OR wallet_transaction_id IS NULL)
                );

            ALTER TABLE platform_fee_rates
                DROP CONSTRAINT platform_fee_rates_category_known,
                ADD CONSTRAINT platform_fee_rates_category_known CHECK (category IN ('partner_cod', 'partner_online', 'vendor'));
        SQL);

        DB::table('platform_fee_rates')->insert([
            'category' => 'vendor',
            'version' => 1,
            'is_enabled' => false,
            'percent' => '0.00',
            'changed_by' => null,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /** Takes every vendor fee record with it, past the guards that keep them. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_fee_entries DISABLE TRIGGER platform_fee_entries_no_delete;
            ALTER TABLE platform_fees DISABLE TRIGGER platform_fees_no_delete;
            ALTER TABLE platform_fee_rates DISABLE TRIGGER platform_fee_rates_no_delete;

            DELETE FROM platform_fee_entries WHERE category = 'vendor';
            DELETE FROM platform_fees WHERE category = 'vendor';
            DELETE FROM platform_fee_rates WHERE category = 'vendor';

            ALTER TABLE platform_fee_entries ENABLE TRIGGER platform_fee_entries_no_delete;
            ALTER TABLE platform_fees ENABLE TRIGGER platform_fees_no_delete;
            ALTER TABLE platform_fee_rates ENABLE TRIGGER platform_fee_rates_no_delete;

            ALTER TABLE platform_fee_rates
                DROP CONSTRAINT platform_fee_rates_category_known,
                ADD CONSTRAINT platform_fee_rates_category_known CHECK (category IN ('partner_cod', 'partner_online'));

            ALTER TABLE platform_fee_entries
                DROP CONSTRAINT platform_fee_entries_one_wallet,
                DROP CONSTRAINT platform_fee_entries_category_known,
                ADD CONSTRAINT platform_fee_entries_category_known CHECK (category IN ('partner_cod', 'partner_online')),
                DROP COLUMN supplier_ledger_entry_id;

            ALTER TABLE platform_fees
                DROP CONSTRAINT platform_fees_one_owner,
                DROP CONSTRAINT platform_fees_category_known,
                ADD CONSTRAINT platform_fees_category_known CHECK (category IN ('partner_cod', 'partner_online')),
                DROP COLUMN supplier_payable_id,
                DROP COLUMN supplier_id,
                ALTER COLUMN order_id SET NOT NULL,
                ALTER COLUMN business_account_id SET NOT NULL,
                ALTER COLUMN payment_method SET NOT NULL;
        SQL);
    }
};
