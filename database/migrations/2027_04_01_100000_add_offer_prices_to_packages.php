<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A package's offer (D156): what comes off between two moments, one figure for a
 * new partner's first package (`offer_registration_*`) and one for a partner
 * moving up (`offer_upgrade_*`). Each is a percentage or an amount in Taka, never
 * both, and empty when the offer is not for that purchase. The offer price itself
 * is not stored: it is worked out from these, so it cannot disagree with the
 * regular price in `fee`.
 *
 * `offer_ends_at` empty means the offer runs until someone ends it. Whether an
 * offer is running is never stored: it is worked out from these columns and the
 * clock, so it starts and ends on time with no job in between.
 * `offer_logged_status` is only what the audit log was last told, so an offer
 * that starts or ends by itself is written down once.
 */
return new class extends Migration
{
    private const FOR = ['registration', 'upgrade'];

    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('offer_enabled')->default(false);

            foreach (self::FOR as $for) {
                $table->decimal("offer_{$for}_percent", 5, 2)->nullable();
                $table->decimal("offer_{$for}_amount", 19, 2)->nullable();
            }

            $table->timestampTz('offer_starts_at')->nullable();
            $table->timestampTz('offer_ends_at')->nullable();
            $table->string('offer_logged_status', 16)->nullable();
        });

        foreach (self::FOR as $for) {
            DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_offer_{$for}_one_discount CHECK (offer_{$for}_percent IS NULL OR offer_{$for}_amount IS NULL)");
            DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_offer_{$for}_percent_range CHECK (offer_{$for}_percent IS NULL OR (offer_{$for}_percent > 0 AND offer_{$for}_percent < 100))");
            DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_offer_{$for}_amount_positive CHECK (offer_{$for}_amount IS NULL OR offer_{$for}_amount > 0)");
        }

        DB::statement('ALTER TABLE packages ADD CONSTRAINT packages_offer_ends_after_start CHECK (offer_ends_at IS NULL OR offer_ends_at > offer_starts_at)');
        DB::statement('ALTER TABLE packages ADD CONSTRAINT packages_offer_complete CHECK (NOT offer_enabled OR (offer_starts_at IS NOT NULL AND COALESCE(offer_registration_percent, offer_registration_amount, offer_upgrade_percent, offer_upgrade_amount) IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE packages DROP CONSTRAINT IF EXISTS packages_offer_complete');
        DB::statement('ALTER TABLE packages DROP CONSTRAINT IF EXISTS packages_offer_ends_after_start');

        foreach (self::FOR as $for) {
            foreach (['amount_positive', 'percent_range', 'one_discount'] as $rule) {
                DB::statement("ALTER TABLE packages DROP CONSTRAINT IF EXISTS packages_offer_{$for}_{$rule}");
            }
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'offer_enabled', 'offer_registration_percent', 'offer_registration_amount', 'offer_upgrade_percent', 'offer_upgrade_amount',
                'offer_starts_at', 'offer_ends_at', 'offer_logged_status',
            ]);
        });
    }
};
