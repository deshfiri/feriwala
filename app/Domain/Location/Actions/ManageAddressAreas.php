<?php

namespace App\Domain\Location\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Website\Jobs\AnnounceDeliveryChanged;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;

/**
 * Staff changing the address list and which delivery zone each place is in
 * (D46). Every change is audited and every storefront told. Orders already
 * placed keep the zone and charge they were placed with.
 */
class ManageAddressAreas
{
    public function __construct(
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * Put districts in a zone; their areas with no zone of their own follow.
     *
     * @param  list<int>  $districtIds  `bd_locations` ids
     * @return int how many moved
     */
    public function zoneDistricts(User $actor, array $districtIds, DeliveryArea $zone): int
    {
        return $this->database->transaction(function () use ($actor, $districtIds, $zone): int {
            $moved = AddressDistrict::query()->whereIn('district_id', $districtIds)
                ->where('zone', '!=', $zone->value)->lockForUpdate()->get();

            foreach ($moved as $district) {
                $before = $district->zone;
                $district->forceFill(['zone' => $zone])->save();
                $this->record($actor, 'address_district.zone_changed', $district, ['name' => $district->name_en, 'zone' => $before->value], ['zone' => $zone->value]);
            }

            return $this->told($moved->count());
        });
    }

    /**
     * Put areas in a zone of their own, or back to their district's (null).
     *
     * @param  list<int>  $areaIds
     * @return int how many moved
     */
    public function zoneAreas(User $actor, array $areaIds, ?DeliveryArea $zone): int
    {
        return $this->database->transaction(function () use ($actor, $areaIds, $zone): int {
            $moved = 0;

            foreach (array_chunk($areaIds, 500) as $ids) {
                foreach (AddressArea::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get() as $area) {
                    if ($area->zone === $zone) {
                        continue;
                    }

                    $before = $area->zone;
                    // Staff have now said which zone it is in.
                    $area->forceFill(['zone' => $zone, 'zone_check' => $zone === null ? $area->zone_check : false])->save();
                    $this->record($actor, 'address_area.zone_changed', $area, ['name' => $area->name_en, 'zone' => $before?->value], ['zone' => $zone?->value]);
                    $moved++;
                }
            }

            return $this->told($moved);
        });
    }

    /**
     * @param  array{name_en: string, name_bn: string|null, zone: DeliveryArea|null}  $values
     */
    public function create(User $actor, BdLocation $district, array $values): AddressArea
    {
        return $this->database->transaction(function () use ($actor, $district, $values): AddressArea {
            $this->assertNameFree($district->id, $values['name_en']);

            $area = AddressArea::query()->create([
                'area_key' => $this->freeKey($district, $values['name_en']),
                'district_id' => $district->id,
                ...$values,
                'is_active' => true,
            ]);

            $this->record($actor, 'address_area.created', $area, null, ['name' => $area->name_en, 'district' => $district->name_en, 'zone' => $area->zone?->value]);
            $this->told(1);

            return $area;
        });
    }

    /**
     * Rename an area, move it to another district, switch it on or off.
     *
     * @param  array{name_en: string, name_bn: string|null, district_id: int, is_active: bool}  $values
     */
    public function update(User $actor, AddressArea $area, array $values): void
    {
        $this->database->transaction(function () use ($actor, $area, $values): void {
            /** @var AddressArea $locked */
            $locked = AddressArea::query()->whereKey($area->id)->lockForUpdate()->firstOrFail();
            $fields = ['name_en', 'name_bn', 'district_id', 'is_active'];
            $before = $locked->only($fields);

            if (! BdLocation::query()->ofType(BdLocationType::District)->whereKey($values['district_id'])->exists()) {
                throw ValidationException::withMessages(['district' => __('delivery_zones.errors.district')]);
            }

            $this->assertNameFree($values['district_id'], $values['name_en'], $locked->id);

            $locked->forceFill($values);

            // What it was called still finds it when staff or a customer search.
            if ($before['name_en'] !== $values['name_en']) {
                $locked->aliases = array_values(array_unique([...$locked->aliases, $before['name_en']]));
            }

            // Moved: the older list's place is in the old district, and the
            // audit's suggestion has been answered.
            if ($before['district_id'] !== $values['district_id']) {
                $locked->upazila_id = null;
                $locked->suggested_district_id = null;
                $locked->similar_to = [];
            }

            if (! $locked->isDirty()) {
                return;
            }

            $locked->save();
            $this->record($actor, 'address_area.updated', $locked, $before, $locked->only($fields));
            $this->told(1);
        });
    }

    /**
     * Staff looked at what the audit asked about these areas: they are right
     * as they are.
     *
     * @param  list<int>  $areaIds
     */
    public function accept(User $actor, array $areaIds): int
    {
        return $this->database->transaction(function () use ($actor, $areaIds): int {
            $areas = AddressArea::query()->whereIn('id', $areaIds)->lockForUpdate()->get();

            foreach ($areas as $area) {
                $area->forceFill(['suggested_district_id' => null, 'similar_to' => [], 'zone_check' => false]);

                if ($area->isDirty()) {
                    $area->save();
                    $this->record($actor, 'address_area.reviewed', $area, null, ['name' => $area->name_en]);
                }
            }

            return $areas->count();
        });
    }

    protected function assertNameFree(int $districtId, string $name, ?int $except = null): void
    {
        $taken = AddressArea::query()
            ->where('district_id', $districtId)
            ->whereRaw('lower(name_en) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name_en' => __('delivery_zones.errors.name_taken')]);
        }
    }

    protected function freeKey(BdLocation $district, string $name): string
    {
        $code = mb_substr(ImportAddressAreas::plain($name), 0, 28);
        $code = $code === '' ? 'area' : $code;

        for ($number = 1; ; $number++) {
            $key = ImportAddressAreas::key($district, $number === 1 ? $code : $code.$number);

            if (! AddressArea::query()->where('area_key', $key)->exists()) {
                return $key;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    protected function record(User $actor, string $action, AddressArea|AddressDistrict $subject, ?array $before, ?array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: $subject::class,
            auditableId: $subject->id,
            before: $before,
            after: $after,
            module: 'delivery_settings',
        ));
    }

    protected function told(int $changed): int
    {
        if ($changed > 0) {
            AnnounceDeliveryChanged::dispatch()->afterCommit();
        }

        return $changed;
    }
}
