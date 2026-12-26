<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase invoice for every vendor payable Banij pays (D131, release 4).
 *
 * Banij writes it on the vendor's behalf the moment the money goes into the
 * vendor's wallet: what was supplied, how many units, at what rate, the total,
 * and the wallet entry that paid it. Numbered `PINV-<year>-<six digits>` from
 * its own sequence, and final once written: never updated, never deleted.
 *
 * Payables Banij paid before this release get theirs here, for the amount
 * their wallet entry credited.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE SEQUENCE IF NOT EXISTS supplier_purchase_invoice_numbers START 1;');

        Schema::create('supplier_purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('number', 32)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_payable_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_goods_receipt_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_fulfilment_commitment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();

            $table->string('product_name');
            $table->string('variant_label')->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_rate', 19, 2);
            $table->decimal('total', 19, 2);
            $table->char('currency_code', 3);

            $table->string('settlement_reference', 64);
            $table->timestamp('issued_at');
            $table->timestamp('created_at');

            $table->index(['supplier_id', 'issued_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_purchase_invoices
                ADD CONSTRAINT supplier_purchase_invoices_quantity_positive CHECK (quantity > 0),
                ADD CONSTRAINT supplier_purchase_invoices_rate_not_negative CHECK (unit_rate >= 0),
                ADD CONSTRAINT supplier_purchase_invoices_total_adds_up CHECK (total = quantity * unit_rate),
                ADD CONSTRAINT supplier_purchase_invoices_currency_is_iso CHECK (currency_code ~ '^[A-Z]{3}$'),
                ADD CONSTRAINT supplier_purchase_invoices_number_format CHECK (number ~ '^PINV-[0-9]{4}-[0-9]{6,}$');

            CREATE OR REPLACE FUNCTION feriwala_supplier_purchase_invoice_is_final() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'a purchase invoice is final: it is never changed or deleted'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER supplier_purchase_invoices_no_update
                BEFORE UPDATE ON supplier_purchase_invoices
                FOR EACH ROW EXECUTE FUNCTION feriwala_supplier_purchase_invoice_is_final();

            CREATE TRIGGER supplier_purchase_invoices_no_delete
                BEFORE DELETE ON supplier_purchase_invoices
                FOR EACH ROW EXECUTE FUNCTION feriwala_supplier_purchase_invoice_is_final();

        SQL);

        $this->backfill();
    }

    /**
     * Payables Banij already paid get their invoice, oldest first.
     */
    public function backfill(): void
    {
        DB::unprepared(<<<'SQL'
            -- Payables Banij already paid: one invoice each, for what the
            -- wallet entry credited, units = that amount at the agreed rate.
            INSERT INTO supplier_purchase_invoices (
                public_id, number, supplier_id, supplier_payable_id, supplier_goods_receipt_id,
                supplier_fulfilment_commitment_id, order_id, product_name, variant_label,
                quantity, unit_rate, total, currency_code, settlement_reference, issued_at, created_at
            )
            SELECT
                p.public_id_new,
                'PINV-' || to_char(p.settled_at, 'YYYY') || '-' || lpad(nextval('supplier_purchase_invoice_numbers')::text, 6, '0'),
                p.supplier_id, p.id, p.supplier_goods_receipt_id, p.supplier_fulfilment_commitment_id, p.order_id,
                p.product_name, p.variant_label,
                p.units, p.supplier_rate, p.units * p.supplier_rate, p.currency_code,
                p.settlement_reference, p.settled_at, now()
            FROM (
                SELECT
                    sp.*,
                    -- A ULID's alphabet, from a random UUID: unique and never shown as an id anywhere else.
                    upper(substr(translate(replace(gen_random_uuid()::text, '-', ''), 'ilou', 'ABCD'), 1, 26)) AS public_id_new,
                    COALESCE(oi.product_name, pr.name, 'Product') AS product_name,
                    oi.variant_label,
                    CASE
                        WHEN sp.supplier_rate > 0 THEN floor(e.credit / sp.supplier_rate)::int
                        ELSE sp.quantity
                    END AS units
                FROM supplier_payables sp
                JOIN supplier_ledger_entries e ON e.reference = sp.settlement_reference
                LEFT JOIN order_items oi ON oi.id = sp.order_item_id
                LEFT JOIN supplier_offers so ON so.id = sp.supplier_offer_id
                LEFT JOIN products pr ON pr.id = so.product_id
                WHERE sp.settled_at IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM supplier_purchase_invoices i WHERE i.supplier_payable_id = sp.id)
                ORDER BY sp.settled_at, sp.id
            ) p
            WHERE p.units > 0 AND p.units * p.supplier_rate = (SELECT credit FROM supplier_ledger_entries WHERE reference = p.settlement_reference);
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_purchase_invoices');
        DB::unprepared('DROP FUNCTION IF EXISTS feriwala_supplier_purchase_invoice_is_final(); DROP SEQUENCE IF EXISTS supplier_purchase_invoice_numbers;');
    }
};
