<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A wholesale order's parcel gets a label too, branded as Banij's own: it has
 * no Storefront, so `website_id` may now be empty. A storefront order's label
 * still names its shop — the snapshot fills it whenever the order has one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE shipment_labels ALTER COLUMN website_id DROP NOT NULL');
    }

    public function down(): void
    {
        // Banij-branded labels cannot be given a Storefront they never had:
        // the column only becomes required again while none exist.
        if (DB::table('shipment_labels')->whereNull('website_id')->exists()) {
            throw new RuntimeException('Banij-branded shipping labels exist; website_id cannot be required again.');
        }

        DB::statement('ALTER TABLE shipment_labels ALTER COLUMN website_id SET NOT NULL');
    }
};
