<?php

namespace App\Domain\Account\BusinessIds;

use App\Support\References\BusinessId;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Hands out business IDs (D101) and finds an account by one it had before.
 *
 * One row for partners and one for vendors holds the last serial given. Adding
 * to it locks the row until the surrounding transaction ends, so two accounts
 * registering at once are numbered one after the other; a serial whose account
 * was never saved is not given again. Until the existing accounts' IDs have been
 * replaced ({@see ReplaceBusinessIds}) there is no row, and a new account is
 * numbered the way it was before.
 */
class BusinessIds
{
    public function started(string $kind): bool
    {
        return DB::table('business_id_sequences')->where('kind', $kind)->exists();
    }

    /** A new account's ID, or null while its kind has not started (the existing ones are not replaced yet). */
    public function next(string $kind, CarbonInterface $registered): ?string
    {
        $row = DB::selectOne(
            'UPDATE business_id_sequences SET last_serial = last_serial + 1, updated_at = now() WHERE kind = ? RETURNING last_serial',
            [$kind],
        );

        return $row === null ? null : BusinessId::make($kind, $registered, (int) $row->last_serial);
    }

    /**
     * The accounts that were known by an ID like the one typed before it was
     * replaced: old IDs still find their account, and are never shown.
     */
    public function formerly(string $kind, string $typed): Builder
    {
        return DB::table('business_id_history')
            ->where('kind', $kind)
            ->where('old_id', 'ilike', '%'.addcslashes(trim($typed), '%_\\').'%')
            ->select('owner_id');
    }
}
