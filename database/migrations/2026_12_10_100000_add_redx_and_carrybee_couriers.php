<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * RedX and Carrybee join the couriers Banij can book parcels with, switched off
 * until staff save their keys under Settings → Couriers. Pathao's row already
 * exists. Nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach (['redx' => 'RedX', 'carrybee' => 'Carrybee'] as $code => $name) {
            if (DB::table('courier_providers')->where('code', $code)->exists()) {
                continue;
            }

            DB::table('courier_providers')->insert([
                'code' => $code,
                'name' => $name,
                'is_enabled' => false,
                'supports_api' => true,
                'supports_webhook' => false,
                'supports_label' => true,
                'credentials' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Only while no shipment uses them: a courier with parcels stays.
        DB::table('courier_providers')
            ->whereIn('code', ['redx', 'carrybee'])
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('shipments')->whereColumn('shipments.courier_provider_id', 'courier_providers.id'))
            ->delete();
    }
};
