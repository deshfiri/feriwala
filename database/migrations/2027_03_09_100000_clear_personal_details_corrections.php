<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * There is no personal details step any more (D121), so a partner can no
 * longer be asked to correct their name, country or nationality there. Any
 * such request still open is taken off their list; anything else asked of
 * them stays. Banij corrects those details itself, or sends the identity
 * document back.
 */
return new class extends Migration
{
    private const PERSONAL_FIELDS = ['legal_name', 'nationality', 'country'];

    public function up(): void
    {
        DB::table('business_accounts')
            ->where(function ($query) {
                $query->whereRaw("jsonb_exists(correction_sections::jsonb, 'personal')")
                    ->orWhereRaw('jsonb_exists_any(correction_fields::jsonb, array[?, ?, ?])', self::PERSONAL_FIELDS);
            })
            ->orderBy('id')
            ->select(['id', 'correction_sections', 'correction_fields'])
            ->chunkById(200, function ($accounts) {
                foreach ($accounts as $account) {
                    $sections = array_values(array_diff((array) json_decode((string) $account->correction_sections, true), ['personal']));
                    $fields = array_diff_key((array) json_decode((string) $account->correction_fields, true), array_flip(self::PERSONAL_FIELDS));

                    DB::table('business_accounts')->where('id', $account->id)->update([
                        'correction_sections' => $sections === [] ? null : json_encode($sections),
                        'correction_fields' => $fields === [] ? null : json_encode($fields),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Nothing to restore: the step these asked for no longer exists.
    }
};
