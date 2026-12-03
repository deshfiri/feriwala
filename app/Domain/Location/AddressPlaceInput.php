<?php

namespace App\Domain\Location;

use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Rules\ValidBdLocationHierarchy;
use Closure;

/**
 * Where an address is, as a form sends it: an area of the address list
 * (`area_id`, D46), or the older division → district → upazila → union chain,
 * which apps made before it keep sending. One or the other; the area wins.
 */
class AddressPlaceInput
{
    public function __construct(
        protected AddressDirectory $directory,
    ) {}

    /**
     * @param  list<mixed>  $gate  rules that decide whether an address is asked for at all
     * @return array<string, array<int, mixed>>
     */
    public static function rules(array $gate = []): array
    {
        $older = fn (string $presence, BdLocationType $type): array => [...$gate, 'exclude_unless:area_id,null', $presence, 'integer', new ValidBdLocationHierarchy($type)];

        return [
            /** `id` of an area from the address list. Send this alone, or the four below. */
            'area_id' => [...$gate, 'nullable', 'required_without:district_id', 'string', 'max:80', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || app(AddressDirectory::class)->find($value) === null) {
                    $fail(__('address.errors.area'));
                }
            }],
            /** `id` of a division from the locations lookup. */
            'division_id' => $older('required', BdLocationType::Division),
            /** `id` of a district inside that division. */
            'district_id' => $older('required', BdLocationType::District),
            /** `id` of an upazila inside that district. */
            'upazila_id' => $older('required', BdLocationType::Upazila),
            /** `id` of a union inside that upazila, when there is one. */
            'union_id' => $older('nullable', BdLocationType::Union),
        ];
    }

    /**
     * The places a validated form names.
     *
     * @param  array<string, mixed>  $validated
     * @return array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id: int|null}
     */
    public function resolve(array $validated): array
    {
        $key = $validated['area_id'] ?? null;

        if (is_string($key) && $key !== '') {
            $area = $this->directory->find($key);

            abort_if($area === null, 422, __('address.errors.area'));

            return [
                'division_id' => (int) $area->district->parent_id,
                'district_id' => $area->district_id,
                'upazila_id' => $area->upazila_id,
                'union_id' => null,
                'area_id' => $area->id,
            ];
        }

        return [
            'division_id' => (int) $validated['division_id'],
            'district_id' => (int) $validated['district_id'],
            'upazila_id' => (int) $validated['upazila_id'],
            'union_id' => isset($validated['union_id']) ? (int) $validated['union_id'] : null,
            'area_id' => null,
        ];
    }
}
