<?php

namespace App\Domain\Location\Actions;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Put the bundled District → Area list into the database (D46).
 *
 * Two files in `database/data/address-areas`:
 * - `bd_addresses.json`, the address list itself, as the Project Owner gave it
 *   on 2026-12-05 (the master list, 5,961 areas): every district with its
 *   division, and every area with the postcode it suggests, the other
 *   postcodes it may have and its delivery zone (inside Dhaka, sub-Dhaka or
 *   outside Dhaka);
 * - `banij.json`, what Banij keeps about the same places: each district's
 *   `bd_locations` id, the name shown (the official spelling), its zone and
 *   other spellings; and, for the areas that need it, the id an area already
 *   had, the name shown and what the audit noted.
 *
 * Only what is missing is added or filled. A district or area already in the
 * database (its name, zone, district, on or off) belongs to staff and is never
 * changed; one with no postcode or division yet gets the list's. An area takes
 * the list's zone when it is new, or when its zone is still the one Banij gave
 * it before the list had zones (`zone_was`): a zone staff chose stays. Its own
 * zone is kept only where it differs from its district's. The other
 * exception is a name spelt wrong in the list (`was` → `shown_as`): an area
 * still called by the wrong spelling is renamed, once, and keeps the old
 * spelling as another name, so a search or a courier still finds it; a
 * district the same. And a place the list has twice under two spellings
 * (`blend_into`) is merged: the second is switched off and points at the one
 * kept (`merged_into_id`), whose names and postcodes it joins, so an address
 * saved with either id still reaches the same area. Running it again is always
 * safe. A district `bd_locations` does not have yet is
 * left for the next run.
 */
class ImportAddressAreas
{
    /** The country every address in the list is in. */
    public const COUNTRY = 'Bangladesh';

    public const COUNTRY_CODE = 'BD';

    /** A division as an address names it: the official spelling. */
    protected const DIVISIONS = ['chittagong' => 'Chattogram', 'barisal' => 'Barishal'];

    public function __construct(protected DatabaseManager $database) {}

    /**
     * @return array{districts: int, areas: int, filled: int, renamed: int, rezoned: int, merged: int, missing: list<string>}
     */
    public function handle(): array
    {
        return $this->database->transaction(function (): array {
            $done = ['districts' => 0, 'areas' => 0, 'filled' => 0, 'renamed' => 0, 'rezoned' => 0, 'merged' => 0, 'missing' => []];
            $districts = BdLocation::query()->ofType(BdLocationType::District)->get()->keyBy('source_id');
            $listed = collect($this->read('bd_addresses.json'))->keyBy(fn (array $row) => self::plain((string) $row['district']));

            foreach ($this->read('banij.json', 'districts') as $row) {
                $district = $districts->get($row['district']);
                $source = $listed->get(self::plain((string) $row['listed_as']));

                if (! is_array($source)) {
                    throw new RuntimeException("The address list has no district {$row['listed_as']}.");
                }

                if ($district === null) {
                    $done['missing'][] = $row['name'];

                    continue;
                }

                $known = AddressDistrict::query()->firstOrCreate(['district_id' => $district->id], [
                    'name_en' => $row['name'],
                    'name_bn' => $district->name_bn,
                    'aliases' => $row['aliases'],
                    'zone' => $row['zone'],
                    'is_active' => true,
                ]);
                $done['districts'] += $known->wasRecentlyCreated ? 1 : 0;

                // Still called by the spelling the list puts right.
                if (isset($row['was']) && $known->name_en === $row['was']) {
                    $known->forceFill([
                        'name_en' => $row['name'],
                        'aliases' => array_values(array_unique([...$known->aliases, $row['was']])),
                    ])->save();
                    $done['renamed']++;
                }

                if ($known->division_en === null) {
                    $known->forceFill(['division_en' => self::division((string) $source['division'])])->save();
                }

                [$added, $filled, $renamed, $rezoned, $merged] = $this->areas($district, DeliveryArea::from((string) $row['zone']), $source['areas'], $row['areas'], $districts);
                $done['areas'] += $added;
                $done['filled'] += $filled;
                $done['renamed'] += $renamed;
                $done['rezoned'] += $rezoned;
                $done['merged'] += $merged;
            }

            return $done;
        });
    }

    /**
     * @param  DeliveryArea  $districtZone  the zone the district's areas follow
     * @param  list<array<string, mixed>>  $listed  the list's areas of the district
     * @param  list<array<string, mixed>>  $notes  what Banij keeps about some of them
     * @param  Collection<array-key, BdLocation>  $districts
     * @return array{int, int, int, int, int} added, filled, renamed, rezoned, merged
     */
    protected function areas(BdLocation $district, DeliveryArea $districtZone, array $listed, array $notes, $districts): array
    {
        $added = $filled = $renamed = $rezoned = 0;
        // Each place's id, by the name it is shown by, for the merges.
        $keyOf = [];
        $blends = [];
        $notes = collect($notes)->keyBy(fn (array $note) => (string) $note['name']);
        $existing = AddressArea::query()
            ->where('area_key', 'like', self::key($district, '').'%')
            ->orWhere('district_id', $district->id)
            ->get();
        $byKey = $existing->keyBy('area_key');
        $names = $existing->where('district_id', $district->id)->map(fn (AddressArea $area) => mb_strtolower($area->name_en))->flip()->all();
        $taken = $existing->pluck('upazila_id')->filter()->flip()->all();
        $upazilas = BdLocation::query()->ofType(BdLocationType::Upazila)
            ->where('parent_id', $district->id)->where('is_active', true)->get()
            ->keyBy(fn (BdLocation $upazila) => self::plain($upazila->name_en));

        foreach ($listed as $row) {
            $note = $notes->get((string) $row['name'], []);
            $key = self::key($district, (string) ($note['code'] ?? self::plain((string) $row['name'])));
            $shown = (string) ($note['shown_as'] ?? $row['name']);
            // Every other spelling of the place stays a name it is found by.
            $wrong = array_values(array_filter([(string) ($note['was'] ?? ''), ...($note['also_was'] ?? [])]));
            $spellings = array_values(array_unique(array_filter(
                [(string) $row['name'], ...$wrong],
                fn (string $spelling) => $spelling !== '' && $spelling !== $shown,
            )));
            $postcode = self::postcode($row['postal_code'] ?? null);
            $candidates = self::postcodes($row['postal_code_candidates'] ?? []);
            $zone = self::zone($row['delivery_zone'] ?? null);
            // Its own zone only where the district's is not its zone.
            $zone = $zone === $districtZone ? null : $zone;
            $area = $byKey->get($key);
            $keyOf[$shown] = $key;

            if (isset($note['blend_into'])) {
                $blends[$key] = (string) $note['blend_into'];
            }

            if ($area instanceof AddressArea) {
                // Staff own the rest; only a postcode not yet known is filled.
                if ($area->postal_code === null && $postcode !== null) {
                    $area->forceFill(['postal_code' => $postcode, 'postal_code_candidates' => $candidates])->save();
                    $filled++;
                }

                // Still called by a spelling the list puts right, and the right one free.
                if (in_array($area->name_en, $wrong, true) && ! isset($names[mb_strtolower($shown)])) {
                    $area->forceFill([
                        'name_en' => $shown,
                        'aliases' => array_values(array_unique([...$area->aliases, ...$spellings])),
                    ])->save();
                    $names[mb_strtolower($shown)] = true;
                    $renamed++;
                }

                // Still the zone Banij gave it before the list had zones.
                if (array_key_exists('zone_was', $note) && $area->zone?->value === $note['zone_was'] && $area->zone !== $zone) {
                    $area->forceFill(['zone' => $zone, 'zone_check' => false])->save();
                    $rezoned++;
                }

                continue;
            }

            if (isset($names[mb_strtolower($shown)])) {
                continue;
            }

            $upazila = $upazilas->get(self::plain((string) ($note['upazila'] ?? preg_replace('/\s*\(.*$/', '', $shown))));
            $upazila = $upazila !== null && ! isset($taken[$upazila->id]) ? $upazila : null;

            if ($upazila !== null) {
                $taken[$upazila->id] = true;
            }

            AddressArea::query()->create([
                'area_key' => $key,
                'district_id' => $district->id,
                'name_en' => $shown,
                'name_bn' => $upazila?->name_bn,
                'aliases' => array_values(array_unique([...($note['aliases'] ?? []), ...$spellings])),
                'zone' => $zone,
                'upazila_id' => $upazila?->id,
                'suggested_district_id' => isset($note['suggested_district']) ? $districts->get($note['suggested_district'])?->id : null,
                'similar_to' => $note['similar_to'] ?? [],
                'zone_check' => false,
                'postal_code' => $postcode,
                'postal_code_candidates' => $candidates,
                'is_active' => true,
            ]);
            $names[mb_strtolower($shown)] = true;
            $added++;
        }

        // Places Banij had that the list no longer names: merged into the one
        // they are (`blend_into`), or switched off (`retire`); never deleted.
        foreach ($notes as $note) {
            if (($note['listed'] ?? true) !== false || ! isset($note['code'])) {
                continue;
            }

            $key = self::key($district, (string) $note['code']);

            if (isset($note['blend_into'])) {
                $blends[$key] = (string) $note['blend_into'];
            } elseif (($note['retire'] ?? false) === true) {
                AddressArea::query()->where('area_key', $key)->whereNull('merged_into_id')->update(['is_active' => false]);
            }
        }

        return [$added, $filled, $renamed, $rezoned, $this->merge($blends, $keyOf)];
    }

    /**
     * Each place listed twice joins the one kept: switched off, pointing at
     * it, its names and postcodes now the kept one's too. Once only.
     *
     * @param  array<string, string>  $blends  merged area's key => the kept one's name
     * @param  array<string, string>  $keyOf  name shown => key
     */
    protected function merge(array $blends, array $keyOf): int
    {
        $merged = 0;

        foreach ($blends as $key => $into) {
            $area = AddressArea::query()->where('area_key', $key)->first();
            $kept = isset($keyOf[$into]) ? AddressArea::query()->where('area_key', $keyOf[$into])->first() : null;

            if ($area === null || $kept === null || $area->merged_into_id !== null || $area->is($kept)) {
                continue;
            }

            $kept->forceFill([
                'aliases' => array_values(array_unique(array_diff([...$kept->aliases, $area->name_en, ...$area->aliases], [$kept->name_en]))),
                'postal_code' => $kept->postal_code ?? $area->postal_code,
                'postal_code_candidates' => array_values(array_unique(array_diff(
                    [...$kept->postal_code_candidates, ...array_filter([$area->postal_code]), ...$area->postal_code_candidates],
                    [$kept->postal_code],
                ))),
            ])->save();

            $area->forceFill(['is_active' => false, 'merged_into_id' => $kept->id])->save();
            $merged++;
        }

        return $merged;
    }

    /** The id an area keeps for life: its first district and its code. */
    public static function key(BdLocation $district, string $code): string
    {
        return AddressArea::KEY_PREFIX.$district->source_id.':'.$code;
    }

    /** A name reduced to its letters and digits, as two spellings of one name compare. */
    public static function plain(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name)));
    }

    /** A division as an address names it. */
    public static function division(string $name): string
    {
        return self::DIVISIONS[self::plain($name)] ?? trim($name);
    }

    /** The list's delivery zone as Banij names it; null when it gives none. */
    protected static function zone(mixed $value): ?DeliveryArea
    {
        return match ($value) {
            'dhaka_inside' => DeliveryArea::InsideDhaka,
            'dhaka_sub' => DeliveryArea::SubDhaka,
            'dhaka_outside' => DeliveryArea::OutsideDhaka,
            default => null,
        };
    }

    /** Four digits, or null. */
    protected static function postcode(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^\d{4}$/', $value) === 1 ? $value : null;
    }

    /**
     * @return list<string>
     */
    protected static function postcodes(mixed $values): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (mixed $value) => self::postcode($value), is_array($values) ? $values : []),
        )));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function read(string $file, ?string $key = null): array
    {
        $path = database_path('data/address-areas/'.$file);
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : null;
        $rows = $key === null ? $decoded : (is_array($decoded) ? ($decoded[$key] ?? null) : null);

        if (! is_array($rows)) {
            throw new RuntimeException("Bundled address file missing or unreadable: {$path}");
        }

        return array_values($rows);
    }
}
