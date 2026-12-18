<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner updates become Notifications, for partners and for vendors alike
 * (owner, 2026-12-18): one record kept as a draft, edited, scheduled or
 * published, then archived, whoever it is for.
 *
 * The tables are renamed rather than copied, so every update already sent
 * stays, as a partner notification. A delivery belongs to a business account
 * (partners) or to a supplier (vendors).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('partner_announcements', 'announcements');
        Schema::rename('partner_announcement_deliveries', 'announcement_deliveries');

        Schema::table('announcements', function (Blueprint $table) {
            // Whom it is for: Banij's partners or its vendors.
            $table->string('panel', 10)->default('partner')->after('public_id');
            // A label only (owner: "same delivery, just a label").
            $table->string('kind', 20)->default('announcement')->after('panel');
            $table->timestamp('scheduled_at')->nullable()->after('status');
            $table->timestamp('archived_at')->nullable()->after('sent_at');
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();

            $table->index(['panel', 'status', 'id'], 'announcements_by_panel');
            $table->index(['status', 'scheduled_at'], 'announcements_due');
        });

        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->renameColumn('partner_announcement_id', 'announcement_id');
        });

        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('business_account_id')->nullable()->change();
            $table->foreignId('supplier_id')->nullable()->after('business_account_id')->constrained()->cascadeOnDelete();
            $table->unique(['announcement_id', 'supplier_id', 'channel'], 'announcement_delivery_once_vendor');
        });

        DB::statement('ALTER INDEX partner_announcement_delivery_once RENAME TO announcement_delivery_once_partner');
        DB::statement('ALTER INDEX partner_announcement_delivery_counts RENAME TO announcement_delivery_counts');
    }

    public function down(): void
    {
        DB::statement('ALTER INDEX announcement_delivery_counts RENAME TO partner_announcement_delivery_counts');
        DB::statement('ALTER INDEX announcement_delivery_once_partner RENAME TO partner_announcement_delivery_once');

        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->dropUnique('announcement_delivery_once_vendor');
            $table->dropConstrainedForeignId('supplier_id');
        });

        // Vendor deliveries have no business account; they cannot go back.
        DB::table('announcement_deliveries')->whereNull('business_account_id')->delete();

        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('business_account_id')->nullable(false)->change();
            $table->renameColumn('announcement_id', 'partner_announcement_id');
        });

        DB::table('announcements')->where('panel', 'vendor')->delete();

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex('announcements_due');
            $table->dropIndex('announcements_by_panel');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['panel', 'kind', 'scheduled_at', 'archived_at']);
        });

        Schema::rename('announcement_deliveries', 'partner_announcement_deliveries');
        Schema::rename('announcements', 'partner_announcements');
    }
};
