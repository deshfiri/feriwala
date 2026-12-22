<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Account\BusinessIds\BusinessIds;
use App\Domain\Account\Queries\PartnerSearch;
use App\Support\Localization\MobileNumber;
use App\Support\References\BusinessId;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds a vendor by whatever a staff member has to hand, the way partners are
 * found ({@see PartnerSearch}):
 *
 * - their Vendor ID however it is written (`BNJ-V-1226-000012`,
 *   `bnjv1226000012`), or just its last six digits (`000012`, `12`), or an ID
 *   they had before (D102);
 * - their mobile however it is written, or part of it, theirs and the
 *   business's;
 * - their email, theirs and the business's;
 * - the business name and the contact person's name.
 *
 * Several words must each be found, in any of those.
 */
class VendorSearch
{
    private const COMPACT_ID = "regexp_replace(upper(coalesce(suppliers.reference, '')), '[^A-Z0-9]', '', 'g')";

    private const SERIAL = "(CASE WHEN suppliers.reference ~ '^BNJ-V-[0-9]{4}-[0-9]+$' THEN split_part(suppliers.reference, '-', 4)::bigint END)";

    private const MOBILE_DIGITS = "regexp_replace(coalesce(suppliers.mobile, ''), '[^0-9]', '', 'g')";

    private const BUSINESS_PHONE_DIGITS = "regexp_replace(coalesce(suppliers.business_phone, ''), '[^0-9]', '', 'g')";

    public function __construct(protected MobileNumber $mobiles, protected BusinessIds $businessIds) {}

    /** The ids of the vendors matching what was typed, or null when nothing was typed. */
    public function ids(?string $typed): ?Builder
    {
        $typed = Search::clean((string) $typed);

        if ($typed === '') {
            return null;
        }

        return DB::table('suppliers')
            ->where(function (Builder $any) use ($typed): void {
                $this->asAWhole($any, $typed);

                if (! self::isSerial($typed)) {
                    $any->orWhere(fn (Builder $every) => $this->wordByWord($every, $typed));
                }
            })
            ->select('suppliers.id');
    }

    public function narrow(AnyBuilder $query, ?string $typed, string $column): void
    {
        $ids = $this->ids($typed);

        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }
    }

    private static function isSerial(string $typed): bool
    {
        return preg_match('/^[0-9]{1,'.BusinessId::SERIAL_DIGITS.'}$/', (string) preg_replace('/[\s\-]/', '', $typed)) === 1;
    }

    private function asAWhole(Builder $any, string $typed): void
    {
        $compact = Search::compact($typed);

        if (self::isSerial($typed)) {
            $any->orWhereRaw(self::SERIAL.' = ?', [(int) $compact]);

            return;
        }

        if (strlen($compact) >= 3) {
            $any->orWhereRaw(self::COMPACT_ID.' LIKE ?', [Search::contains($compact)]);
        }

        $mobile = $this->mobiles->normalise($typed);

        if ($mobile !== null) {
            $any->orWhere('suppliers.mobile', $mobile)->orWhere('suppliers.business_phone', $mobile);
        }

        $digits = preg_match('/^[0-9+\s\-().]+$/', $typed) === 1 ? (string) preg_replace('/[^0-9]/', '', $typed) : '';

        if (strlen($digits) >= 4) {
            $any->orWhereRaw(self::MOBILE_DIGITS.' LIKE ?', [Search::contains($digits)])
                ->orWhereRaw(self::BUSINESS_PHONE_DIGITS.' LIKE ?', [Search::contains($digits)]);
        }

        $any->orWhereIn('suppliers.id', $this->businessIds->formerly(BusinessId::VENDOR, $typed));
    }

    private function wordByWord(Builder $every, string $typed): void
    {
        foreach (Search::words($typed) as $word) {
            $like = Search::contains($word);
            $compact = Search::compact($word);

            $every->where(function (Builder $one) use ($like, $compact, $word): void {
                $one->where('suppliers.business_name', 'ilike', $like)
                    ->orWhere('suppliers.contact_person_name', 'ilike', $like)
                    ->orWhere('suppliers.email', 'ilike', $like)
                    ->orWhere('suppliers.business_email', 'ilike', $like);

                if (strlen($compact) >= 3 && (! ctype_digit($compact) || strlen($compact) > BusinessId::SERIAL_DIGITS)) {
                    $one->orWhereRaw(self::COMPACT_ID.' LIKE ?', [Search::contains($compact)]);
                }

                if (preg_match('/^\+?[0-9()\-.]{4,}$/', $word) === 1) {
                    $digits = (string) preg_replace('/[^0-9]/', '', $word);
                    $one->orWhereRaw(self::MOBILE_DIGITS.' LIKE ?', [Search::contains($digits)])
                        ->orWhereRaw(self::BUSINESS_PHONE_DIGITS.' LIKE ?', [Search::contains($digits)]);
                }
            });
        }
    }
}
