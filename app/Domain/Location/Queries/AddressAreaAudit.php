<?php

namespace App\Domain\Location\Queries;

use App\Domain\Location\Actions\ImportAddressAreas;
use App\Domain\Location\Models\AddressArea;
use Illuminate\Support\Collection;

/**
 * What looks wrong in the address list (D46), for staff to look at. Nothing is
 * ever changed by it: an area that looks misplaced may be exactly what staff
 * meant.
 *
 *   - `duplicate`  the same name twice in one district;
 *   - `district`   the name belongs to another district;
 *   - `spelling`   another area of the district reads like the same place;
 *   - `zone`       far from Dhaka city but charged as inside it.
 *
 * The same name in more than one district is not a problem: the address list
 * has many (Sreepur, Kaliganj), and an area is always chosen within its
 * district.
 */
class AddressAreaAudit
{
    public const ISSUES = ['duplicate', 'district', 'spelling', 'zone'];

    /**
     * @return array<int, list<string>> issue names by area id; areas with none are left out
     */
    public function issues(): array
    {
        /** @var Collection<int, AddressArea> $areas */
        $areas = AddressArea::query()
            ->where('is_active', true)
            ->get(['id', 'district_id', 'name_en', 'zone', 'suggested_district_id', 'similar_to', 'zone_check']);

        $inDistrict = $areas->groupBy(fn (AddressArea $area) => $area->district_id.'|'.ImportAddressAreas::plain($area->name_en));
        $names = $areas->groupBy('district_id')->map(fn (Collection $group) => $group->pluck('name_en')->map(fn (string $name) => mb_strtolower($name))->flip());
        $issues = [];

        foreach ($areas as $area) {
            $found = [];

            if ($inDistrict->get($area->district_id.'|'.ImportAddressAreas::plain($area->name_en), collect())->count() > 1) {
                $found[] = 'duplicate';
            }

            if ($area->suggested_district_id !== null && $area->suggested_district_id !== $area->district_id) {
                $found[] = 'district';
            }

            foreach ($area->similar_to as $other) {
                if ($names->get($area->district_id, collect())->has(mb_strtolower($other))) {
                    $found[] = 'spelling';

                    break;
                }
            }

            if ($area->zone_check && $area->zone === null) {
                $found[] = 'zone';
            }

            if ($found !== []) {
                $issues[$area->id] = $found;
            }
        }

        return $issues;
    }

    /**
     * @param  array<int, list<string>>  $issues
     * @return array<string, int>
     */
    public static function counts(array $issues): array
    {
        $counts = array_fill_keys(self::ISSUES, 0);

        foreach ($issues as $found) {
            foreach ($found as $issue) {
                $counts[$issue]++;
            }
        }

        return $counts;
    }
}
