<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website customer notifications (D42): what each website sends its
 * customers, and SMS charged to the website owner's wallet.
 *
 * `websites.notification_settings` holds the shop's own switches (email and
 * SMS, per event). `sms_messages` learns which website an SMS was sent for
 * and its charge: worked out once the SMS has been sent (`pending`), then
 * taken from the owner's wallet together with every other pending charge
 * as soon as there is money (`collected`, with the one wallet transaction
 * that took them). An SMS is never held back for money. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->json('notification_settings')->nullable();
        });

        Schema::table('sms_messages', function (Blueprint $table) {
            $table->foreignId('website_id')->nullable()->after('business_account_id')->constrained('websites')->nullOnDelete();
            $table->decimal('charge_amount', 19, 2)->nullable();
            $table->char('charge_currency_code', 3)->nullable();
            // null: not charged (a platform SMS, or the price was ৳0); pending; collected.
            $table->string('charge_status', 12)->nullable();
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->timestamp('charged_at')->nullable();

            $table->index(['business_account_id', 'charge_status']);
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropIndex(['business_account_id', 'charge_status']);
            $table->dropConstrainedForeignId('wallet_transaction_id');
            $table->dropConstrainedForeignId('website_id');
            $table->dropColumn(['charge_amount', 'charge_currency_code', 'charge_status', 'charged_at']);
        });

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('notification_settings');
        });
    }
};
