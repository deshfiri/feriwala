<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A partner or vendor may be suspended for a period (D149): when it ends, or
 * null for one that lasts until staff lift it, as every suspension did before.
 *
 * Additive: an account suspended already stays suspended until it is lifted.
 */
return new class extends Migration
{
    private const TABLES = ['business_accounts', 'suppliers'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('suspended_until')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('suspended_until');
            });
        }
    }
};
