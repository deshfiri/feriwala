<?php

use App\Support\References\VendorNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every vendor's reference becomes a vendor number — `BJV` and eight digits,
 * like a partner's `BJ` number — in place of the dated `SUP-…` code.
 *
 * The column is locked against change by `suppliers_locked_columns`, so the
 * trigger is switched off for exactly this update, inside the migration's own
 * transaction, and switched straight back on. Each number is checked against
 * every other vendor's, old and new, before it is written. Nothing else stores a
 * vendor's reference, so nothing else needs rewriting.
 */
return new class extends Migration
{
    public function up(): void
    {
        $vendors = DB::table('suppliers')->orderBy('id')->get(['id', 'reference']);

        if ($vendors->isEmpty()) {
            return;
        }

        $taken = $vendors->pluck('reference')->flip()->all();

        DB::statement('ALTER TABLE suppliers DISABLE TRIGGER suppliers_locked_columns');

        try {
            foreach ($vendors as $vendor) {
                if (VendorNumber::matches((string) $vendor->reference)) {
                    continue;
                }

                do {
                    $number = VendorNumber::generate();
                } while (isset($taken[$number]));

                $taken[$number] = true;

                DB::table('suppliers')->where('id', $vendor->id)->update(['reference' => $number]);
            }
        } finally {
            DB::statement('ALTER TABLE suppliers ENABLE TRIGGER suppliers_locked_columns');
        }
    }

    /**
     * Not undone: the old codes were random too, and handing back a different
     * random code would only change every vendor's number a second time.
     */
    public function down(): void {}
};
