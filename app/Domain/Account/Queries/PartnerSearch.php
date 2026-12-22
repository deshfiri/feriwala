<?php

namespace App\Domain\Account\Queries;

use App\Domain\Account\BusinessIds\BusinessIds;
use App\Support\Localization\MobileNumber;
use App\Support\References\BusinessId;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds a partner by whatever a staff member has to hand (Project Owner,
 * 2026-12-22): one search for every list that looks for a partner.
 *
 * - their Partner ID however it is written: `BNJ-P-1226-000123`,
 *   `bnjp1226000123`, `1226-000123`, and an ID they had before (D102);
 * - the last six digits of it alone: `000123`, `123`, `০০০১২৩` (a number of
 *   up to six digits alone is that serial, not every ID with it inside);
 * - their mobile however it is written: `01712-345678`, `+880 1712 345678`,
 *   or part of it — the owner's and the business's own;
 * - their email, the owner's and the business's;
 * - their business name and the owner's name.
 *
 * Several words must each be found ("karim 01712", "textiles dhaka"), in any
 * of those. Bangla digits count as English ones.
 */
class PartnerSearch
{
    /** Words looked at, at most: a pasted paragraph is not a search. */
    private const MOST_WORDS = 6;

    /** The Partner ID with only its letters and digits: `BNJP1226000123`. */
    private const COMPACT_ID = "regexp_replace(upper(coalesce(business_accounts.partner_number, '')), '[^A-Z0-9]', '', 'g')";

    /** The running serial of a business ID, or null for one in another form. */
    private const SERIAL = "(CASE WHEN business_accounts.partner_number ~ '^BNJ-P-[0-9]{4}-[0-9]+$' THEN split_part(business_accounts.partner_number, '-', 4)::bigint END)";

    private const OWNER_MOBILE_DIGITS = "regexp_replace(coalesce(partner_owner.mobile, ''), '[^0-9]', '', 'g')";

    private const BUSINESS_MOBILE_DIGITS = "regexp_replace(coalesce(business_accounts.business_mobile, ''), '[^0-9]', '', 'g')";

    public function __construct(protected MobileNumber $mobiles, protected BusinessIds $businessIds) {}

    /**
     * The ids of the partners (business accounts) matching what was typed, or
     * null when nothing was typed.
     */
    public function ids(?string $typed): ?Builder
    {
        $typed = self::clean((string) $typed);

        if ($typed === '') {
            return null;
        }

        return DB::table('business_accounts')
            ->leftJoin('users as partner_owner', 'partner_owner.id', '=', 'business_accounts.owner_id')
            ->where(function (Builder $any) use ($typed): void {
                $this->asAWhole($any, $typed);

                // A number of up to six digits alone means the ID: not every email or name with a 3 in it.
                if (! self::isSerial($typed)) {
                    $any->orWhere(fn (Builder $every) => $this->wordByWord($every, $typed));
                }
            })
            ->select('business_accounts.id');
    }

    /**
     * Narrow a query to the partners matching what was typed, through the
     * column that holds the partner's id. Nothing typed narrows nothing.
     */
    public function narrow(AnyBuilder $query, ?string $typed, string $column): void
    {
        $ids = $this->ids($typed);

        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }
    }

    /**
     * The best matches first, on a query of business accounts: the partner whose
     * ID or number it is, then a business whose name starts with it.
     */
    public function rank(AnyBuilder $query, ?string $typed): void
    {
        $typed = self::clean((string) $typed);

        if ($typed === '') {
            return;
        }

        // Never equal to an empty ID: something typed with no letter or digit in it.
        $compact = self::compact($typed) === '' ? '#' : self::compact($typed);
        $serial = ctype_digit($compact) && strlen($compact) <= BusinessId::SERIAL_DIGITS ? (int) $compact : -1;
        $mobile = $this->mobiles->normalise($typed) ?? '';

        $query->orderByRaw(
            'CASE WHEN '.self::COMPACT_ID.' = ? OR '.self::SERIAL.' = ?'
            .' OR EXISTS (SELECT 1 FROM users WHERE users.id = business_accounts.owner_id AND (users.mobile = ? OR lower(users.email) = ?))'
            .' OR business_accounts.business_mobile = ? THEN 0'
            .' WHEN business_accounts.name ILIKE ? THEN 1 ELSE 2 END',
            [$compact, $serial, $mobile, mb_strtolower($typed), $mobile, self::like($typed, start: true)],
        );
    }

    /** What was typed, trimmed, with Bangla digits as English ones ({@see Search::clean()}). */
    public static function clean(string $typed): string
    {
        return Search::clean($typed);
    }

    /** Only a number of up to six digits: the end of a Partner ID. */
    private static function isSerial(string $typed): bool
    {
        return preg_match('/^[0-9]{1,'.BusinessId::SERIAL_DIGITS.'}$/', (string) preg_replace('/[\s\-]/', '', $typed)) === 1;
    }

    /** The ID's part that is not a letter or digit gone: `BNJ-P-1226-000123` is `BNJP1226000123`. */
    private static function compact(string $typed): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));
    }

    private static function like(string $text, bool $start = false): string
    {
        return ($start ? '' : '%').addcslashes($text, '%_\\').'%';
    }

    /** What only makes sense of the whole: an ID, a serial, a mobile number, an old ID. */
    private function asAWhole(Builder $any, string $typed): void
    {
        $compact = self::compact($typed);
        $digits = preg_match('/^[0-9+\s\-().]+$/', $typed) === 1 ? (string) preg_replace('/[^0-9]/', '', $typed) : '';

        // The last six digits of a Partner ID, with or without the zeros in front.
        if ($compact !== '' && ctype_digit($compact) && strlen($compact) <= BusinessId::SERIAL_DIGITS) {
            $any->orWhereRaw(self::SERIAL.' = ?', [(int) $compact]);
        }

        // An ID, or part of one, however it is spaced.
        if (strlen($compact) >= 3 && (! ctype_digit($compact) || strlen($compact) > BusinessId::SERIAL_DIGITS)) {
            $any->orWhereRaw(self::COMPACT_ID.' LIKE ?', ['%'.$compact.'%']);
        }

        // A mobile number in any form, or the part of one typed.
        $mobile = $this->mobiles->normalise($typed);

        if ($mobile !== null) {
            $any->orWhere('partner_owner.mobile', $mobile)->orWhere('business_accounts.business_mobile', $mobile);
        }

        if (strlen($digits) >= 4) {
            $any->orWhereRaw(self::OWNER_MOBILE_DIGITS.' LIKE ?', ['%'.$digits.'%'])
                ->orWhereRaw(self::BUSINESS_MOBILE_DIGITS.' LIKE ?', ['%'.$digits.'%']);
        }

        // An ID the partner had before business IDs: never shown, still found.
        // Not for a short number, which every old ID has somewhere in it.
        if (! self::isSerial($typed)) {
            $any->orWhereIn('business_accounts.id', $this->businessIds->formerly(BusinessId::PARTNER, $typed));
        }
    }

    /** Every word found in a name, an email, the ID or a number. */
    private function wordByWord(Builder $every, string $typed): void
    {
        foreach (array_slice(explode(' ', $typed), 0, self::MOST_WORDS) as $word) {
            $like = self::like($word);
            $compact = self::compact($word);
            $digits = (string) preg_replace('/[^0-9]/', '', $word);

            $every->where(function (Builder $one) use ($like, $compact, $digits, $word): void {
                $one->where('business_accounts.name', 'ilike', $like)
                    ->orWhere('partner_owner.name', 'ilike', $like)
                    ->orWhere('partner_owner.email', 'ilike', $like)
                    ->orWhere('business_accounts.business_email', 'ilike', $like);

                // A short number alone is a serial (above), not any ID with those digits in it.
                if (strlen($compact) >= 3 && (! ctype_digit($compact) || strlen($compact) > BusinessId::SERIAL_DIGITS)) {
                    $one->orWhereRaw(self::COMPACT_ID.' LIKE ?', ['%'.$compact.'%']);
                }

                if (strlen($digits) >= 4 && preg_match('/^[0-9+\-()]+$/', $word) === 1) {
                    $one->orWhereRaw(self::OWNER_MOBILE_DIGITS.' LIKE ?', ['%'.$digits.'%'])
                        ->orWhereRaw(self::BUSINESS_MOBILE_DIGITS.' LIKE ?', ['%'.$digits.'%']);
                }
            });
        }
    }
}
