<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A vendor's home address in the Banij address format, as a partner's already
 * is (D133): kept in the vendor's address book as `residential`, beside the
 * registered and pickup addresses. The profile's text column stays, written
 * from it, for the app and documents; an older text one is shown until a
 * Banij address replaces it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE shared_addresses DROP CONSTRAINT shared_addresses_type_matches_owner;
            ALTER TABLE shared_addresses ADD CONSTRAINT shared_addresses_type_matches_owner CHECK (
                (owner_type = 'business_account' AND type IN ('business', 'operational', 'residential'))
                OR (owner_type = 'supplier' AND type IN ('registered', 'pickup', 'return', 'residential'))
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM shared_addresses WHERE owner_type = 'supplier' AND type = 'residential';
            ALTER TABLE shared_addresses DROP CONSTRAINT shared_addresses_type_matches_owner;
            ALTER TABLE shared_addresses ADD CONSTRAINT shared_addresses_type_matches_owner CHECK (
                (owner_type = 'business_account' AND type IN ('business', 'operational', 'residential'))
                OR (owner_type = 'supplier' AND type IN ('registered', 'pickup', 'return'))
            );
        SQL);
    }
};
