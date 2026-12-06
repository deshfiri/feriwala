<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A website's customer can hold an account there (D53).
 *
 * Still one record per website and mobile number, as before: the same number or
 * email on another partner's shop is another customer, never merged. What is
 * added is what an account needs on top of that record:
 *
 *   - `email_normalized` — the email trimmed and lowercased, what matching and
 *     uniqueness read; `email` keeps what the customer typed;
 *   - `registered_at` — when the customer opened an account on this website;
 *   - `mobile_verified_at`, `email_verified_at` — when they proved they own
 *     the number or the email with a code. Only a verified number or email
 *     brings their earlier guest orders into the account.
 *
 * A verified email belongs to one account per website (a partial unique index);
 * the same email on another website is another account.
 *
 * Existing records: the email is normalised, and a customer who already had an
 * account on the storefront (`is_guest` false) counts as registered from when
 * they were first recorded. Nobody is verified by this: that takes a code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_customers', function (Blueprint $table) {
            $table->string('email_normalized', 254)->nullable()->after('email');
            $table->timestampTz('registered_at')->nullable()->after('is_guest');
            $table->timestampTz('mobile_verified_at')->nullable()->after('registered_at');
            $table->timestampTz('email_verified_at')->nullable()->after('mobile_verified_at');
            $table->index(['website_id', 'email_normalized'], 'website_customers_email_normalized_index');
            $table->index(['website_id', 'registered_at'], 'website_customers_registered_index');
        });

        DB::statement("UPDATE website_customers SET email_normalized = lower(btrim(email)) WHERE email IS NOT NULL AND btrim(email) <> ''");
        DB::statement('UPDATE website_customers SET registered_at = created_at WHERE is_guest = false AND registered_at IS NULL');

        DB::statement('CREATE UNIQUE INDEX website_customers_verified_email_unique ON website_customers (website_id, email_normalized) WHERE email_verified_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS website_customers_verified_email_unique');

        Schema::table('website_customers', function (Blueprint $table) {
            $table->dropIndex('website_customers_registered_index');
            $table->dropIndex('website_customers_email_normalized_index');
            $table->dropColumn(['email_normalized', 'registered_at', 'mobile_verified_at', 'email_verified_at']);
        });
    }
};
