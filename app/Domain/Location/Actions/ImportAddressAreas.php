<?php

namespace App\Domain\Location\Actions;

use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Put the bundled District → Area list (D46, `database/data/address-areas`)
 * into the database.
 *
 * Only what is not there yet is added. A district or area already in the
 * database — its name, zone, district, on or off — belongs to staff, and an
 * import never changes it, so running it again is always safe. A district the
 * `bd_locations` directory does not have yet is left for the next run.
 */
class ImportAddressAreas
{
    public function __construct(protected DatabaseManager $database) {}

    /**
     * @return array{districts: int, areas: int, missing: list<string>}
     */
    public function handle(): array
    {
        return $this->database->transaction(function (): array {
            $added = ['districts' => 0, 'areas' => 0, 'missing' => []];
            $districts = BdLocation::query()->ofType(BdLocationType::District)->get()->keyBy('source_id');

            foreach ($this->bundled() as $row) {
                $district = $districts->get($row['district']);

                if ($district === null) {
                    $added['missing'][] = $row['name'];

                    continue;
                }

                $known = AddressDistrict::query()->firstOrCreate(['district_id' => $district->id], [
                    'name_en' => $row['name'],
                    'name_bn' => $district->name_bn,
                    'aliases' => $row['aliases'],
                    'zone' => $row['zone'],
                    'is_active' => true,
                ]);
                $added['districts'] += $known->wasRecentlyCreated ? 1 : 0;

                $added['areas'] += $this->areas($district, $row['areas'], $districts);
            }

            return $added;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<array-key, BdLocation>  $districts
     */
    protected function areas(BdLocation $district, array $rows, $districts): int
    {
        $added = 0;
        $existing = AddressArea::query()
            ->where('area_key', 'like', self::key($district, '').'%')
            ->orWhere('district_id', $district->id)
            ->get();
        $keys = $existing->pluck('area_key')->flip();
        $names = $existing->where('district_id', $district->id)->map(fn (AddressArea $area) => mb_strtolower($area->name_en))->flip();
        $taken = $existing->pluck('upazila_id')->filter()->flip()->all();
        $upazilas = BdLocation::query()->ofType(BdLocationType::Upazila)
            ->where('parent_id', $district->id)->where('is_active', true)->get()
            ->keyBy(fn (BdLocation $upazila) => self::plain($upazila->name_en));

        foreach ($rows as $row) {
            $key = self::key($district, (string) $row['code']);

            if ($keys->has($key) || $names->has(mb_strtolower((string) $row['name']))) {
                continue;
            }

            $upazila = $upazilas->get(self::plain((string) ($row['upazila'] ?? preg_replace('/\s*\(.*$/', '', (string) $row['name']))));
            $upazila = $upazila !== null && ! isset($taken[$upazila->id]) ? $upazila : null;

            if ($upazila !== null) {
                $taken[$upazila->id] = true;
            }

            AddressArea::query()->create([
                'area_key' => $key,
                'district_id' => $district->id,
                'name_en' => $row['name'],
                'name_bn' => $upazila?->name_bn,
                'aliases' => $row['aliases'] ?? [],
                'zone' => $row['zone'] ?? null,
                'upazila_id' => $upazila?->id,
                'suggested_district_id' => isset($row['suggested_district']) ? $districts->get($row['suggested_district'])?->id : null,
                'similar_to' => $row['similar_to'] ?? [],
                'zone_check' => (bool) ($row['zone_check'] ?? false),
                'is_active' => true,
            ]);
            $added++;
        }

        return $added;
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

    /**
     * @return list<array{district: string, name: string, aliases: list<string>, zone: string, areas: list<array<string, mixed>>}>
     */
    protected function bundled(): array
    {
        $path = database_path('data/address-areas/areas.json');
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : null;

        if (! is_array($decoded) || ! is_array($decoded['districts'] ?? null)) {
            throw new RuntimeException("Bundled address area file missing or unreadable: {$path}");
        }

        return array_values($decoded['districts']);
    }
}
