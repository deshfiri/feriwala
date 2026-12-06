<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Banij stops deleting accounts (2026-12-06, config/accounts.php).
 *
 * 1. Any request to be erased that is still waiting is closed as refused, with a
 *    note saying why: nothing was changed on the account.
 * 2. Accounts erased before this rule kept their records but showed as
 *    "Deleted …", which read as if the account and its history were gone. They
 *    are Closed accounts: the placeholder name says so instead. Their real names
 *    were already replaced and cannot be brought back.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('account_deletion_requests')
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'decided_at' => now(),
                'decision_note' => 'Banij no longer deletes accounts. Nothing was changed on this account. Ask Banij support if it should be deactivated.',
                'updated_at' => now(),
            ]);

        DB::table('users')->whereNotNull('erased_at')->where('name', 'Deleted account')->update(['name' => 'Closed account']);
        DB::table('business_accounts')->whereNotNull('erased_at')->where('name', 'like', 'Deleted account %')
            ->update(['name' => DB::raw("'Closed account ' || substr(name, length('Deleted account ') + 1)")]);
        DB::table('websites')->where('name', 'Deleted website')->update(['name' => 'Closed website']);
        DB::table('suppliers')->whereNotNull('erased_at')->where('business_name', 'like', 'Deleted supplier %')
            ->update([
                'business_name' => DB::raw("'Closed supplier ' || substr(business_name, length('Deleted supplier ') + 1)"),
                'contact_person_name' => 'Closed',
            ]);
    }

    public function down(): void
    {
        // Names only; a closed request stays closed.
        DB::table('users')->whereNotNull('erased_at')->where('name', 'Closed account')->update(['name' => 'Deleted account']);
        DB::table('business_accounts')->whereNotNull('erased_at')->where('name', 'like', 'Closed account %')
            ->update(['name' => DB::raw("'Deleted account ' || substr(name, length('Closed account ') + 1)")]);
        DB::table('websites')->where('name', 'Closed website')->update(['name' => 'Deleted website']);
        DB::table('suppliers')->whereNotNull('erased_at')->where('business_name', 'like', 'Closed supplier %')
            ->update([
                'business_name' => DB::raw("'Deleted supplier ' || substr(business_name, length('Closed supplier ') + 1)"),
                'contact_person_name' => 'Deleted',
            ]);
    }
};
