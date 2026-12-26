<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vendors open and follow support tickets as partners do (D137, release 2).
 *
 * A ticket is a partner's or a vendor's, never both: `supplier_id` sits beside
 * `business_account_id` with a check that exactly one is set. A vendor is one
 * login, so a vendor's ticket, its messages, its rating and what it has read
 * are the vendor's own: the user columns are left empty for them and the
 * ticket says whose they are. A vendor's message is marked `vendor`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('business_account_id')->constrained('suppliers')->restrictOnDelete();
            $table->index(['supplier_id', 'status', 'last_activity_at']);
        });

        DB::statement('ALTER TABLE support_tickets ALTER COLUMN business_account_id DROP NOT NULL');
        DB::statement('ALTER TABLE support_tickets ALTER COLUMN created_by DROP NOT NULL');
        DB::statement('ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_one_owner CHECK ((business_account_id IS NULL) <> (supplier_id IS NULL))');
        // A partner's ticket always names the person who opened it.
        DB::statement('ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_partner_creator CHECK (business_account_id IS NULL OR created_by IS NOT NULL)');

        DB::statement('ALTER TABLE support_ticket_messages ALTER COLUMN author_id DROP NOT NULL');
        DB::statement('ALTER TABLE support_ticket_messages DROP CONSTRAINT support_ticket_messages_author_check');
        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_author_check CHECK (author_type IN ('partner', 'staff', 'vendor'))");
        // Only a vendor's message has no user behind it: the vendor is the ticket's.
        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_author_present CHECK (author_type = 'vendor' OR author_id IS NOT NULL)");

        DB::statement('ALTER TABLE support_ticket_feedback ALTER COLUMN author_id DROP NOT NULL');

        Schema::table('support_ticket_reads', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('user_id')->constrained('suppliers')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE support_ticket_reads ALTER COLUMN user_id DROP NOT NULL');
        DB::statement('ALTER TABLE support_ticket_reads DROP CONSTRAINT support_ticket_reads_support_ticket_id_user_id_unique');
        DB::statement('ALTER TABLE support_ticket_reads ADD CONSTRAINT support_ticket_reads_one_reader CHECK ((user_id IS NULL) <> (supplier_id IS NULL))');
        DB::statement('CREATE UNIQUE INDEX support_ticket_reads_user_unique ON support_ticket_reads (support_ticket_id, user_id) WHERE user_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX support_ticket_reads_supplier_unique ON support_ticket_reads (support_ticket_id, supplier_id) WHERE supplier_id IS NOT NULL');

        // The vendor a ticket's email or SMS went to.
        Schema::table('support_notification_deliveries', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('user_id')->constrained('suppliers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('support_notification_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
        });

        DB::statement('DROP INDEX IF EXISTS support_ticket_reads_supplier_unique');
        DB::statement('DROP INDEX IF EXISTS support_ticket_reads_user_unique');
        DB::statement('ALTER TABLE support_ticket_reads DROP CONSTRAINT IF EXISTS support_ticket_reads_one_reader');
        DB::table('support_ticket_reads')->whereNull('user_id')->delete();
        Schema::table('support_ticket_reads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
            $table->unique(['support_ticket_id', 'user_id']);
        });

        DB::statement('ALTER TABLE support_ticket_messages DROP CONSTRAINT IF EXISTS support_ticket_messages_author_present');
        DB::statement('ALTER TABLE support_ticket_messages DROP CONSTRAINT support_ticket_messages_author_check');
        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_author_check CHECK (author_type IN ('partner', 'staff'))");

        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_partner_creator');
        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_one_owner');
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropIndex(['supplier_id', 'status', 'last_activity_at']);
            $table->dropConstrainedForeignId('supplier_id');
        });
    }
};
