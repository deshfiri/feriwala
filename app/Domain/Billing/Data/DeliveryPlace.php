<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;

/**
 * Where an order goes, resolved: its district, its area when one was chosen
 * (or stands for the old-list place that was), and the zone that gives (D46).
 */
readonly class DeliveryPlace
{
    public function __construct(
        public BdLocation $district,
        public ?AddressArea $area,
        public DeliveryArea $zone,
    ) {}

    /**
     * Its part of what an order keeps about its delivery charge.
     *
     * @return array{zone: string, district: string, area: array{id: string, name: string}|null}
     */
    public function toBreakdown(): array
    {
        return [
            'zone' => $this->zone->value,
            'district' => $this->district->name_en,
            'area' => $this->area === null ? null : ['id' => $this->area->area_key, 'name' => $this->area->name_en],
        ];
    }
}
