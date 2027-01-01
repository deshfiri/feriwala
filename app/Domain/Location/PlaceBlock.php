<?php

namespace App\Domain\Location;

use App\Domain\Location\Models\AddressArea;
use Illuminate\Validation\ValidationException;

/**
 * One address in the Banij format as a form sends it, `{name}_place[...]`
 * (area, detailed address, postcode): checked whole and resolved to the
 * address book's places. A block left empty is no address, unless asked for.
 * Shared by the vendor's addresses and a partner's home (D128, D133).
 */
class PlaceBlock
{
    public function __construct(protected AddressPlaceInput $places) {}

    /**
     * @return array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id: int|null, detailed_address: string, postcode: string|null}|null
     *
     * @throws ValidationException naming `{name}_place.{field}`
     */
    public function read(mixed $place, string $name, bool $required = false): ?array
    {
        $filled = is_array($place) && array_filter($place, fn ($value) => filled($value)) !== [];

        if (! $filled && ! $required) {
            return null;
        }

        $validator = validator(is_array($place) ? $place : [], [
            ...AddressPlaceInput::rules(),
            'detailed_address' => ['required', 'string', 'max:500'],
            'postcode' => ['nullable', 'string', 'regex:/^\d{4}$/'],
        ], [
            'area_id.required_without' => __('address.banij.area_required'),
            'detailed_address.required' => __('address.banij.detailed_required'),
        ]);

        if ($validator->fails()) {
            $errors = [];

            foreach ($validator->errors()->messages() as $field => $messages) {
                $errors[$name.'_place.'.$field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        $validated = $validator->validated();
        $resolved = $this->places->resolve($validated);
        $postcode = filled($validated['postcode'] ?? null) ? (string) $validated['postcode'] : null;

        return [
            ...$resolved,
            'detailed_address' => trim((string) $validated['detailed_address']),
            // As the address book keeps it: the area's own when none is given.
            'postcode' => $postcode ?? ($resolved['area_id'] === null ? null : AddressArea::query()->whereKey($resolved['area_id'])->value('postal_code')),
        ];
    }
}
