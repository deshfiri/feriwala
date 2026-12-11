<?php

use App\Domain\Order\Enums\ContactChannel;
use App\Domain\Order\Enums\ContactOutcome;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The customer contact log (D59): every call or message staff had with an
 * order's customer, whether they got through, what was said and what happens
 * next. Append-only, like staff notes: a wrong entry is answered by another.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_customer_contacts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('channel', 16);
            $table->string('direction', 8);
            $table->string('outcome', 24);
            $table->text('summary')->nullable();
            $table->string('next_step', 500)->nullable();
            $table->timestampTz('follow_up_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['order_id', 'created_at']);
            $table->index('follow_up_at');
        });

        $channels = implode(', ', array_map(fn (ContactChannel $case) => "'{$case->value}'", ContactChannel::cases()));
        $outcomes = implode(', ', array_map(fn (ContactOutcome $case) => "'{$case->value}'", ContactOutcome::cases()));

        DB::unprepared(<<<SQL
            ALTER TABLE order_customer_contacts ADD CONSTRAINT order_customer_contacts_channel_known CHECK (channel IN ({$channels}));
            ALTER TABLE order_customer_contacts ADD CONSTRAINT order_customer_contacts_outcome_known CHECK (outcome IN ({$outcomes}));
            ALTER TABLE order_customer_contacts ADD CONSTRAINT order_customer_contacts_direction_known CHECK (direction IN ('outbound', 'inbound'));

            CREATE OR REPLACE FUNCTION feriwala_order_customer_contact_is_append_only() RETURNS trigger AS \$\$
            BEGIN
                RAISE EXCEPTION 'a customer contact entry is never changed or deleted; log another'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            \$\$ LANGUAGE plpgsql;

            CREATE TRIGGER order_customer_contacts_no_update
                BEFORE UPDATE ON order_customer_contacts
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_customer_contact_is_append_only();

            CREATE TRIGGER order_customer_contacts_no_delete
                BEFORE DELETE ON order_customer_contacts
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_customer_contact_is_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_customer_contacts_no_delete ON order_customer_contacts;
            DROP TRIGGER IF EXISTS order_customer_contacts_no_update ON order_customer_contacts;
            DROP FUNCTION IF EXISTS feriwala_order_customer_contact_is_append_only();
        SQL);

        Schema::dropIfExists('order_customer_contacts');
    }
};
