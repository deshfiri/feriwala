<?php

use App\Support\Localization\InternationalMobile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Phone numbers stored before every form used the shared phone field: staff
 * and partner mobiles, old address contacts and warehouse courier numbers.
 * Each one that the phone service can read is rewritten in E.164 (a national
 * number is read as Bangladeshi, as those forms assumed). Anything it cannot
 * read is left exactly as it was, and a mobile that would collide with
 * another person's is left too; both are counted in the log. Never undone:
 * the E.164 form is the same number.
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: string, 2: bool}> table, column, unique */
    private const COLUMNS = [
        ['users', 'mobile', true],
        ['user_addresses', 'contact_mobile', false],
        ['warehouses', 'courier_phone', false],
    ];

    public function up(): void
    {
        $mobiles = app(InternationalMobile::class);

        foreach (self::COLUMNS as [$table, $column, $unique]) {
            if (! DB::getSchemaBuilder()->hasColumn($table, $column)) {
                continue;
            }

            $changed = $skipped = 0;

            DB::table($table)
                ->select(['id', $column])
                ->whereNotNull($column)
                ->where($column, '!~', '^\+[1-9][0-9]{7,14}$')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($table, $column, $unique, $mobiles, &$changed, &$skipped) {
                    foreach ($rows as $row) {
                        $value = trim((string) $row->{$column});
                        $e164 = $value === '' ? null : $mobiles->read($value, null, 'BD');

                        if ($e164 === null
                            || ($unique && DB::table($table)->where($column, $e164)->where('id', '!=', $row->id)->exists())) {
                            $skipped++;

                            continue;
                        }

                        DB::table($table)->where('id', $row->id)->update([$column => $e164]);
                        $changed++;
                    }
                });

            if ($changed + $skipped > 0) {
                Log::info('Phone numbers normalised to E.164.', compact('table', 'column', 'changed', 'skipped'));
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the E.164 form is the same number.
    }
};
