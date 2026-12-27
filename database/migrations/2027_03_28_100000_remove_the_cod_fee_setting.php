<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The COD fee's own setting goes (D140). The Platform fee took its place, and what is left
 * of the COD fee, an exchange of an order paid before that, goes by the rate its order was
 * settled at.
 *
 * What it was set to on the day it was replaced is kept for good, as the first rate of
 * Partner Selling paid on delivery. A rollback puts it back at that.
 */
return new class extends Migration
{
    private const KEY = 'delivery.success_fee_percent';

    public function up(): void
    {
        DB::table('settings')->where('key', self::KEY)->delete();
    }

    public function down(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => self::KEY,
            'group' => 'delivery',
            'type' => 'decimal',
            'value' => DB::table('platform_fee_rates')->where('category', 'partner_cod')->where('version', 1)->value('percent'),
            'label' => 'COD fee (%)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
