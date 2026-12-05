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
use App\Domain\Location\Queries\AreaAddress;
use App\Domain\Website\Jobs\AnnounceDeliveryChanged;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;

/*
 * District → Area, the address list every address is chosen from (D46): the
 * bundled list, its delivery zones, and the older list's places still working.
 */

/** Dhaka's Sub-Dhaka areas, exactly as they were asked for. */
const SUB_DHAKA_AREAS = [
    'Savar', 'Savar Cantonment', 'Ashulia', 'Baipayl', 'Amin Bazar', 'Birulia', 'Dhamrai', 'Keraniganj', 'Jinjira',
    'Zinzira', 'Kalatia', 'Kaliganj - Keraniganj', 'Kadamtali (Keraniganj)', 'Ruhitpur', 'Chunkutia', 'Ati Bazar', 'Hasnabad',
];

describe('the bundled list', function () {
    beforeEach(function () {
        app(ImportBdLocations::class)->handle('import');
        $this->added = app(ImportAddressAreas::class)->handle();
        $this->dhaka = BdLocation::query()->ofType(BdLocationType::District)->where('source_id', '26')->sole();
        $this->zone = fn (AddressArea $area) => app(OrderDeliveryCharges::class)->placeOf($area)?->zone;
    });

    it('has every district and area, in the zones that were asked for', function () {
        expect($this->added)->toBe(['districts' => 64, 'areas' => AddressArea::query()->count(), 'filled' => 0, 'renamed' => 0, 'rezoned' => 0, 'merged' => 0, 'missing' => []])
            ->and(AddressArea::query()->count())->toBeGreaterThan(1300)
            ->and(AddressDistrict::query()->where('zone', 'inside_dhaka')->pluck('name_en')->all())->toBe(['Dhaka'])
            ->and(AddressDistrict::query()->where('zone', 'outside_dhaka')->count())->toBe(63);

        // Each area is in the zone the list gives it.
        $zones = fn (string $district) => AddressArea::query()->whereHas('addressDistrict', fn ($query) => $query->where('name_en', $district))->get()
            ->countBy(fn (AddressArea $area) => ($this->zone)($area)->value)->sortKeys()->all();
        $sub = AddressArea::query()->where('district_id', $this->dhaka->id)->get()
            ->filter(fn (AddressArea $area) => ($this->zone)($area) === DeliveryArea::SubDhaka)->pluck('name_en')->all();

        expect($zones('Dhaka'))->toBe(['inside_dhaka' => 516, 'outside_dhaka' => 1, 'sub_dhaka' => 132])
            ->and($zones('Narayanganj'))->toBe(['outside_dhaka' => 21, 'sub_dhaka' => 31])
            ->and($zones('Gazipur'))->toBe(['outside_dhaka' => 66, 'sub_dhaka' => 39])
            ->and($zones('Munshiganj'))->toBe(['outside_dhaka' => 82])
            // The 17 first asked for are among them.
            ->and(array_values(array_intersect(SUB_DHAKA_AREAS, $sub)))->toBe(SUB_DHAKA_AREAS)
            ->and(AddressArea::query()->where('area_key', 'area:26:kalindi')->sole()->zone)->toBe(DeliveryArea::SubDhaka)
            // An area keeps a zone of its own only where its district's is not its zone.
            ->and(AddressArea::query()->where('district_id', $this->dhaka->id)->where('zone', 'inside_dhaka')->exists())->toBeFalse()
            ->and(AddressArea::query()->whereNotIn('district_id', BdLocation::query()->ofType(BdLocationType::District)->whereIn('name_en', ['Dhaka', 'Narayanganj', 'Gazipur'])->pluck('id'))->whereNotNull('zone')->exists())->toBeFalse()
            // The list settles every zone: none is left for staff to confirm.
            ->and(AddressArea::query()->where('zone_check', true)->exists())->toBeFalse();
    });

    it('moves an area to the list\'s zone while it is still in the zone Banij gave it, and leaves a zone staff chose', function () {
        $in = fn (string $district, string $name) => AddressArea::query()->where('name_en', $name)
            ->whereHas('addressDistrict', fn ($query) => $query->where('name_en', $district))->sole();
        // As a database from before the list had zones has them.
        $tongi = tap($in('Gazipur', 'Tongi'), fn (AddressArea $area) => $area->forceFill(['zone' => null])->save());
        $boardBazar = tap($in('Dhaka', 'Board Bazar'), fn (AddressArea $area) => $area->forceFill(['zone' => null])->save());
        // One staff put in a zone of their choosing.
        $konabari = tap($in('Gazipur', 'Konabari'), fn (AddressArea $area) => $area->forceFill(['zone' => DeliveryArea::InsideDhaka])->save());

        expect(app(ImportAddressAreas::class)->handle()['rezoned'])->toBe(2)
            ->and(($this->zone)($tongi->refresh()))->toBe(DeliveryArea::SubDhaka)
            ->and(($this->zone)($boardBazar->refresh()))->toBe(DeliveryArea::SubDhaka)
            ->and($konabari->refresh()->zone)->toBe(DeliveryArea::InsideDhaka)
            ->and(app(ImportAddressAreas::class)->handle()['rezoned'])->toBe(0);
    });

    it('has no place twice in a district: the pairs the list had are merged', function () {
        $twice = array_keys(array_filter(app(AddressAreaAudit::class)->issues(), fn (array $found) => in_array('duplicate', $found, true)));

        expect($twice)->toBe([]);
    });

    it('makes every name of the list an area of its own, but a wrong spelling only the right one\'s other name', function () {
        $names = collect(json_decode((string) file_get_contents(database_path('data/address-areas/bd_addresses.json')), true))
            ->sum(fn (array $district) => count($district['areas']));
        $joydebpur = AddressArea::query()->where('district_id', $this->dhaka->id)->where('name_en', 'Joydebpur')->sole();
        $bogura = fn () => AddressArea::query()->where('is_active', true)
            ->whereHas('addressDistrict', fn ($query) => $query->where('name_en', 'Bogura'));

        // The 15 wrong spellings (Bogra Sadar, Comilla Sadar, ...) are no areas of their own.
        expect(AddressArea::query()->where('is_active', true)->count())->toBe($names - 15)
            ->and($bogura()->where('name_en', 'Bogra Sadar')->exists())->toBeFalse()
            ->and($bogura()->where('name_en', 'Bogura Sadar')->sole()->aliases)->toContain('Bogra Sadar')
            // The older list's audit notes are settled; one name in many districts is no problem.
            ->and($joydebpur->suggested_district_id)->toBeNull()
            ->and(($this->zone)($joydebpur))->toBe(DeliveryArea::SubDhaka)
            ->and(app(AddressAreaAudit::class)->issues())->toBe([]);
    });

    it('merges a wrong spelling made an area of its own into the right one, and tells the storefronts once', function () {
        $bogura = fn () => AddressArea::query()->whereHas('addressDistrict', fn ($query) => $query->where('name_en', 'Bogura'));
        $right = $bogura()->where('name_en', 'Bogura Sadar')->sole();
        // As an earlier import left it: "Bogra Sadar" an area of its own, and only that.
        $right->forceFill(['aliases' => []])->save();
        $wrong = AddressArea::query()->create([
            'area_key' => preg_replace('/:[^:]+$/', ':bograsadar2', $right->area_key), 'district_id' => $right->district_id,
            'name_en' => 'Bogra Sadar', 'aliases' => [], 'similar_to' => [], 'postal_code' => '5800', 'is_active' => true,
        ]);

        Queue::fake();
        $done = app(ImportAddressAreas::class)->handle();

        Queue::assertPushed(AnnounceDeliveryChanged::class, 1);
        app(ImportAddressAreas::class)->handle();
        // A run that changes nothing tells no one.
        Queue::assertPushed(AnnounceDeliveryChanged::class, 1);

        expect($done['merged'])->toBe(1)
            ->and($wrong->refresh()->is_active)->toBeFalse()
            ->and($wrong->merged_into_id)->toBe($right->id)
            ->and($right->refresh()->aliases)->toContain('Bogra Sadar')
            ->and(app(AddressDirectory::class)->find($wrong->area_key)?->is($right))->toBeTrue();
    });

    it('is safe to run again, and never undoes what staff changed', function () {
        $area = AddressArea::query()->where('name_en', 'Dhanmondi 32')->sole();
        $area->forceFill(['name_en' => 'Dhanmondi 32 R/A', 'zone' => DeliveryArea::SubDhaka, 'is_active' => false])->save();
        AddressDistrict::query()->where('name_en', 'Gazipur')->update(['zone' => 'sub_dhaka']);

        expect(app(ImportAddressAreas::class)->handle())->toBe(['districts' => 0, 'areas' => 0, 'filled' => 0, 'renamed' => 0, 'rezoned' => 0, 'merged' => 0, 'missing' => []]);

        $area->refresh();
        expect($area->name_en)->toBe('Dhanmondi 32 R/A')
            ->and($area->zone)->toBe(DeliveryArea::SubDhaka)
            ->and($area->is_active)->toBeFalse()
            ->and(AddressDistrict::query()->where('name_en', 'Gazipur')->sole()->zone)->toBe(DeliveryArea::SubDhaka);
    });

    it('gives every area the postcode it suggests and every district its division, from the list the Project Owner gave', function () {
        // The list's 5,961 names, less the 15 wrong spellings that are only another area's name.
        expect(AddressArea::query()->count())->toBe(5946)
            ->and(AddressArea::query()->whereNull('postal_code')->exists())->toBeFalse();

        $savar = AddressArea::query()->where('area_key', 'area:26:savar')->sole();
        $sreepur = AddressArea::query()->where('area_key', 'like', 'area:%')->where('name_en', 'Sreepur')->whereHas('addressDistrict', fn ($district) => $district->where('name_en', 'Gazipur'))->sole();

        expect($savar->postal_code)->toBe('1340')
            ->and($sreepur->postal_code)->toBe('1740')
            ->and($sreepur->postal_code_candidates)->toContain('1743')
            // The official spellings are what an address shows.
            ->and(AddressDistrict::query()->where('district_id', $this->dhaka->id)->sole()->division_en)->toBe('Dhaka')
            ->and(AddressDistrict::query()->where('name_en', 'Chattogram')->sole()->division_en)->toBe('Chattogram')
            ->and(AddressDistrict::query()->where('name_en', 'Barguna')->sole()->division_en)->toBe('Barishal')
            ->and(AddressDistrict::query()->where('name_en', 'Jamalpur')->sole()->division_en)->toBe('Mymensingh')
            ->and(AddressDistrict::query()->whereNull('division_en')->exists())->toBeFalse();
    });

    it('keeps every area id it had, and adds the areas the new list brings', function () {
        foreach (['area:26:savar', 'area:26:nayabazar2', 'area:15:chattogrampolitechnicinstitu', 'area:1:kachuabagerhat'] as $key) {
            expect(AddressArea::query()->where('area_key', $key)->exists())->toBeTrue();
        }

        expect(AddressArea::query()->whereIn('area_key', ['area:26:dhakagpo', 'area:26:dilkusha', 'area:93:kagmari', 'area:15:mohra'])->pluck('postal_code', 'area_key')->all())
            ->toEqual(['area:26:dhakagpo' => '1000', 'area:26:dilkusha' => '1223', 'area:93:kagmari' => '1901', 'area:15:mohra' => '4208']);
    });

    it('shows the real name of a place the list spells wrong, and still finds it by the old spelling', function () {
        $bhaluka = AddressArea::query()->where('name_en', 'Bhaluka')->sole();

        expect($bhaluka->aliases)->toContain('Valuka')
            ->and(AddressArea::query()->where('name_en', 'Valuka')->exists())->toBeFalse()
            ->and(AddressArea::query()->where('name_en', 'Austagram')->exists())->toBeTrue();

        // An area still called by the wrong spelling is renamed once; one staff renamed is left alone.
        $bhaluka->forceFill(['name_en' => 'Valuka', 'aliases' => []])->save();
        $sreemangal = AddressArea::query()->where('name_en', 'Austagram')->sole();
        $sreemangal->forceFill(['name_en' => 'Ashtagram'])->save();

        expect(app(ImportAddressAreas::class)->handle()['renamed'])->toBe(1)
            ->and($bhaluka->refresh()->name_en)->toBe('Bhaluka')
            ->and($bhaluka->aliases)->toContain('Valuka')
            ->and($sreemangal->refresh()->name_en)->toBe('Ashtagram')
            ->and(app(ImportAddressAreas::class)->handle()['renamed'])->toBe(0);
    });

    it('merges a place the list no longer names into the one it is, and the old id still reaches it', function () {
        $nayabazar = AddressArea::query()->where('area_key', 'area:26:nayabazar2')->sole();
        // As a database from before has it: "Naya Bazar", the same place listed twice.
        $old = AddressArea::query()->create([
            'area_key' => 'area:26:nayabazar', 'district_id' => $this->dhaka->id, 'name_en' => 'Naya Bazar',
            'aliases' => [], 'similar_to' => [], 'is_active' => true,
        ]);
        $directory = app(AddressDirectory::class);

        expect(app(ImportAddressAreas::class)->handle()['merged'])->toBe(1)
            ->and($old->refresh()->is_active)->toBeFalse()
            ->and($old->merged_into_id)->toBe($nayabazar->id)
            ->and($nayabazar->refresh()->aliases)->toContain('Naya Bazar')
            ->and($directory->find('area:26:nayabazar')?->is($nayabazar))->toBeTrue()
            ->and(collect($directory->areas('district:30:26'))->pluck('name.en')->all())->not->toContain('Naya Bazar')
            // The district names are the official ones; the old spellings still find them.
            ->and(AddressDistrict::query()->where('name_en', 'Cumilla')->sole()->aliases)->toContain('Comilla')
            ->and(AddressDistrict::query()->where('name_en', 'Barishal')->exists())->toBeTrue();

        // Once only: running it again merges nothing twice.
        expect(app(ImportAddressAreas::class)->handle()['merged'])->toBe(0);
    });

    it('resolves the whole address from the area, and keeps a corrected postcode', function () {
        $address = app(AreaAddress::class);

        expect($address->resolve('area:26:savar'))->toMatchArray([
            'area' => 'Savar', 'district' => 'Dhaka', 'division' => 'Dhaka', 'postcode' => '1340',
            'country' => 'Bangladesh', 'country_code' => 'BD',
        ])
            ->and($address->resolve('area:26:savar', '1344')['postcode'])->toBe('1344')
            ->and($address->resolve('area:26:savar', '13x4')['postcode'])->toBe('1340')
            ->and($address->resolve('area:99:nowhere'))->toBeNull()
            // An address saved before gains what it lacks, and keeps what it has.
            ->and($address->complete(['line1' => 'House 1', 'area_id' => 'area:26:savar', 'postcode' => '1341']))
            ->toMatchArray(['postcode' => '1341', 'division' => 'Dhaka', 'country' => 'Bangladesh', 'country_code' => 'BD']);
    });

    it('fills a postcode an area does not have yet, and never changes one it has', function () {
        $savar = AddressArea::query()->where('area_key', 'area:26:savar')->sole();
        $dhanmondi = AddressArea::query()->where('name_en', 'Dhanmondi 32')->sole();
        $savar->forceFill(['postal_code' => null, 'postal_code_candidates' => []])->save();
        $dhanmondi->forceFill(['postal_code' => '1205'])->save();

        expect(app(ImportAddressAreas::class)->handle()['filled'])->toBe(1)
            ->and($savar->refresh()->postal_code)->toBe('1340')
            ->and($dhanmondi->refresh()->postal_code)->toBe('1205');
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
