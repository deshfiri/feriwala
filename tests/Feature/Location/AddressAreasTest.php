<?php

use App\Domain\Address\Models\SharedAddress;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Location\Actions\ImportAddressAreas;
use App\Domain\Location\Actions\ImportBdLocations;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressAreaAudit;
use App\Domain\Location\Queries\AddressDirectory;
use Illuminate\Database\QueryException;

/*
 * District → Area, the address list every address is chosen from (D46): the
 * bundled list, its delivery zones, and the older list's places still working.
 */

/** Dhaka's Sub-Dhaka areas, exactly as they were asked for. */
const SUB_DHAKA_AREAS = [
    'Savar', 'Savar Cantonment', 'Ashulia', 'Baipayl', 'Amin Bazar', 'Birulia', 'Dhamrai', 'Keranigonj', 'Jinjira',
    'Zinzira', 'Kalatia', 'Kaliganj - Keraniganj', 'Kodomtoli (Keraniganj)', 'Ruhitpur', 'Chunkutia', 'Ati Bazar', 'Hasnabad',
];

describe('the bundled list', function () {
    beforeEach(function () {
        app(ImportBdLocations::class)->handle('import');
        $this->added = app(ImportAddressAreas::class)->handle();
        $this->dhaka = BdLocation::query()->ofType(BdLocationType::District)->where('source_id', '26')->sole();
        $this->zone = fn (AddressArea $area) => app(OrderDeliveryCharges::class)->placeOf($area)?->zone;
    });

    it('has every district and area, in the zones that were asked for', function () {
        expect($this->added)->toBe(['districts' => 64, 'areas' => AddressArea::query()->count(), 'missing' => []])
            ->and(AddressArea::query()->count())->toBeGreaterThan(1300)
            ->and(AddressDistrict::query()->where('zone', 'inside_dhaka')->pluck('name_en')->all())->toBe(['Dhaka'])
            ->and(AddressDistrict::query()->where('zone', 'outside_dhaka')->count())->toBe(63);

        $dhaka = AddressArea::query()->where('district_id', $this->dhaka->id)->get();

        $sub = $dhaka->filter(fn (AddressArea $area) => ($this->zone)($area) === DeliveryArea::SubDhaka)->pluck('name_en')->sort()->values()->all();

        expect($sub)->toBe(collect(SUB_DHAKA_AREAS)->sort()->values()->all())
            ->and($dhaka->reject(fn (AddressArea $area) => in_array($area->name_en, SUB_DHAKA_AREAS, true))
                ->every(fn (AddressArea $area) => ($this->zone)($area) === DeliveryArea::InsideDhaka))->toBeTrue()
            // No area of another district has a zone of its own.
            ->and(AddressArea::query()->where('district_id', '!=', $this->dhaka->id)->whereNotNull('zone')->exists())->toBeFalse();
    });

    it('has no place twice in a district, but for the one pair left for staff to decide', function () {
        $twice = array_keys(array_filter(app(AddressAreaAudit::class)->issues(), fn (array $found) => in_array('duplicate', $found, true)));

        expect(AddressArea::query()->whereKey($twice)->orderBy('name_en')->pluck('name_en')->all())->toBe(['Naya Bazar', 'Nayabazar']);
    });

    it('finds the places that look like another district\'s, and never moves them by itself', function () {
        $joydebpur = AddressArea::query()->where('district_id', $this->dhaka->id)->where('name_en', 'Joydebpur')->sole();

        expect($joydebpur->suggested_district_id)->not->toBe($this->dhaka->id)
            ->and(app(AddressAreaAudit::class)->issues()[$joydebpur->id])->toContain('district')
            ->and(($this->zone)($joydebpur))->toBe(DeliveryArea::InsideDhaka);
    });

    it('is safe to run again, and never undoes what staff changed', function () {
        $area = AddressArea::query()->where('name_en', 'Dhanmondi 32')->sole();
        $area->forceFill(['name_en' => 'Dhanmondi 32 R/A', 'zone' => DeliveryArea::SubDhaka, 'is_active' => false])->save();
        AddressDistrict::query()->where('name_en', 'Gazipur')->update(['zone' => 'sub_dhaka']);

        expect(app(ImportAddressAreas::class)->handle())->toBe(['districts' => 0, 'areas' => 0, 'missing' => []]);

        $area->refresh();
        expect($area->name_en)->toBe('Dhanmondi 32 R/A')
            ->and($area->zone)->toBe(DeliveryArea::SubDhaka)
            ->and($area->is_active)->toBeFalse()
            ->and(AddressDistrict::query()->where('name_en', 'Gazipur')->sole()->zone)->toBe(DeliveryArea::SubDhaka);
    });

    it('puts an address saved with the older list in the zone of the area that stands for it', function () {
        $charges = app(OrderDeliveryCharges::class);
        $upazila = fn (string $name) => BdLocation::query()->ofType(BdLocationType::Upazila)->where('parent_id', $this->dhaka->id)->where('name_en', $name)->sole();

        foreach (['Savar', 'Dhamrai', 'Keraniganj'] as $name) {
            expect($charges->placeOf($upazila($name))?->zone)->toBe(DeliveryArea::SubDhaka);

            $union = BdLocation::query()->ofType(BdLocationType::Union)->where('parent_id', $upazila($name)->id)->first();
            expect($union)->not->toBeNull()->and($charges->placeOf($union)?->zone)->toBe(DeliveryArea::SubDhaka);
        }

        expect($charges->placeOf($this->dhaka)?->zone)->toBe(DeliveryArea::InsideDhaka);
    });

    it('lists districts, and a district\'s areas with the older id each replaces', function () {
        $directory = app(AddressDirectory::class);
        $districts = $directory->districts();
        $dhaka = collect($districts)->firstWhere('name.en', 'Dhaka');
        $savar = collect($directory->areas($dhaka['id']))->firstWhere('name.en', 'Savar');

        expect($districts)->toHaveCount(64)
            ->and($dhaka['zone'])->toBe('inside_dhaka')
            ->and($savar['id'])->toBe('area:26:savar')
            ->and($savar['zone'])->toBe('sub_dhaka')
            ->and($savar['replaces'])->toStartWith('upazila:26:')
            ->and($directory->areas((string) $this->dhaka->id))->toHaveCount(count($directory->areas($dhaka['id'])))
            ->and($directory->areas('district:30:99999'))->toBeNull()
            ->and($directory->areas('nonsense'))->toBeNull();
    });
});

/** An area of a district, as staff would have it. */
function addressAreaTest(BdLocation $district, string $name, ?DeliveryArea $zone = null, ?BdLocation $upazila = null): AddressArea
{
    AddressDistrict::query()->firstOrCreate(['district_id' => $district->id], ['name_en' => $district->name_en, 'zone' => DeliveryArea::OutsideDhaka]);

    return AddressArea::query()->create([
        'area_key' => ImportAddressAreas::key($district, ImportAddressAreas::plain($name)),
        'district_id' => $district->id, 'name_en' => $name, 'zone' => $zone, 'upazila_id' => $upazila?->id,
    ]);
}

it('never lets an area\'s id change, two of a name in one district, or a zone that is not one', function (array $change) {
    $chain = addressTestLocationChain();
    addressAreaTest($chain['district'], 'North');
    $area = addressAreaTest($chain['district'], 'South');

    expect(fn () => AddressArea::query()->whereKey($area->id)->update($change))->toThrow(QueryException::class);
})->with([
    'its id' => [['area_key' => 'area:x:y']],
    'a taken name' => [['name_en' => 'NORTH']],
    'a made-up zone' => [['zone' => 'moon']],
]);

describe('an address that names an area', function () {
    beforeEach(function () {
        $this->account = testBusinessAccount();
        $this->chain = addressTestLocationChain();
        $this->area = addressAreaTest($this->chain['district'], 'Court Para');
        $this->fields = [
            'type' => 'business', 'contact_name' => 'Karim', 'contact_mobile' => '+8801711111111', 'detailed_address' => 'House 1',
        ];
    });

    it('is saved, shown and changed by its area alone', function () {
        $this->actingAs($this->account->owner)->post(route('addresses.store'), [...$this->fields, 'area_id' => $this->area->area_key])->assertSessionHasNoErrors();

        $address = SharedAddress::query()->sole();

        expect($address->area_id)->toBe($this->area->id)
            ->and($address->district_id)->toBe($this->chain['district']->id)
            ->and($address->division_id)->toBe($this->chain['division']->id)
            ->and($address->upazila_id)->toBeNull()
            ->and($address->location_snapshot['upazila']['en'])->toBe('Court Para')
            ->and($address->location_snapshot['area']['en'])->toBe('Court Para');

        // Back to the older four: both still work.
        $this->actingAs($this->account->owner)->put(route('addresses.update', $address->public_id), [
            ...$this->fields, 'area_id' => null,
            'division_id' => $this->chain['division']->id, 'district_id' => $this->chain['district']->id, 'upazila_id' => $this->chain['upazila']->id,
        ])->assertSessionHasNoErrors();

        expect($address->refresh()->area_id)->toBeNull()->and($address->upazila_id)->toBe($this->chain['upazila']->id);
    });

    it('is refused when the area is unknown, off, or missing with the older four', function (?string $key, string $field) {
        if ($key === 'off') {
            $this->area->forceFill(['is_active' => false])->save();
            $key = $this->area->area_key;
        }

        $this->actingAs($this->account->owner)->post(route('addresses.store'), [...$this->fields, 'area_id' => $key])->assertSessionHasErrors($field);

        expect(SharedAddress::query()->exists())->toBeFalse();
    })->with([
        'unknown' => ['area:1:nowhere', 'area_id'],
        'off' => ['off', 'area_id'],
        'nothing at all' => [null, 'area_id'],
    ]);

    it('offers its districts and areas to the form', function () {
        $this->actingAs($this->account->owner)->getJson(route('locations.districts'))->assertOk()
            ->assertJsonPath('data.0.name.en', $this->chain['district']->name_en);
        $this->actingAs($this->account->owner)->getJson(route('locations.areas', ['district' => $this->chain['district']->id]))->assertOk()
            ->assertJsonPath('data.0.id', $this->area->area_key);
        $this->actingAs($this->account->owner)->getJson(route('locations.areas', ['district' => '0']))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('locations.districts'))->assertUnauthorized();
    });
});
