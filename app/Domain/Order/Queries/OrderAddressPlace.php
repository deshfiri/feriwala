<?php

namespace App\Domain\Order\Queries;

use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\ReviseOrderDetails;

/**
 * Where an order's address sits in the District → Area list, as the address
 * editor's picker opens on it. Shared by the admin and the partner editors so
 * both open on the same place.
 */
class OrderAddressPlace
{
    public function __construct(
        protected AddressDirectory $directory,
    ) {}

    /**
     * The district and area an address was saved with. An area of the older
     * list opens on its district, and on the area that stands for its upazila.
     * An address that only names them (a wholesale order's, and older ones) is
     * looked up by those names. Null when nothing says where it is.
     *
     * @param  array<string, mixed>|null  $address
     * @param  bool  $byName  false where the place is used as it opens, not only shown: a new order is priced from it, so somebody has to pick it
     * @return array{district: array{id: int, source_id: string, name_en: string, name_bn: string}|null, upazila: array{id: int, source_id: string, name_en: string, name_bn: string}|null, area: array{id: string, name: array{en: string, bn: string}}|null}|null
     */
    public function of(?array $address, bool $byName = true): ?array
    {
        $key = $address[ReviseOrderDetails::AREA] ?? null;
        $place = is_string($key) && $key !== '' ? app(DeliveryAreas::class)->find($key) : null;
        $option = fn (?BdLocation $location) => $location === null ? null : [
            'id' => $location->id,
            'source_id' => $location->source_id,
            'name_en' => $location->name_en,
            'name_bn' => $location->name_bn,
        ];

        if ($place instanceof AddressArea) {
            return ['district' => $option($place->district), 'upazila' => null, 'area' => $place->toOption()];
        }

        if ($place instanceof BdLocation) {
            $district = null;
            $upazila = null;

            for ($node = $place; $node !== null; $node = $node->parentLocation) {
                if ($node->type === BdLocationType::Upazila) {
                    $upazila = $node;
                }

                if ($node->type === BdLocationType::District) {
                    $district = $node;
                }
            }

            return $district === null ? null : ['district' => $option($district), 'upazila' => $option($upazila), 'area' => null];
        }

        $named = $address === null || ! $byName ? null : $this->directory->named(
            $this->words($address, ['district', 'city']),
            $this->words($address, ['area', 'city', 'upazila', 'union']),
        );

        return $named === null ? null : [
            'district' => $option($named[0]->district),
            'upazila' => null,
            'area' => $named[1]?->toOption(),
        ];
    }

    /**
     * @param  array<string, mixed>  $address
     * @param  list<string>  $fields
     * @return list<string>
     */
    protected function words(array $address, array $fields): array
    {
        return array_values(array_filter(
            array_map(fn (string $field) => $address[$field] ?? null, $fields),
            fn (mixed $value): bool => is_string($value) && trim($value) !== '',
        ));
    }
}
