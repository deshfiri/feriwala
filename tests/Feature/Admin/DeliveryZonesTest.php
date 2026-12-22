<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Website\Jobs\AnnounceDeliveryChanged;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Support\Money\Currency;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Delivery settings: which zone every district and area is in, and the
 * extra charge per kilogram (D46).
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->geo = deliveryTestDhakaGeography();

    AddressDistrict::query()->create(['district_id' => $this->geo['gazipur']->id, 'name_en' => 'Gazipur', 'zone' => DeliveryArea::OutsideDhaka]);

    $area = fn (string $district, string $code, string $name, array $more = []) => AddressArea::query()->create([
        'area_key' => "area:{$district}:{$code}", 'district_id' => $this->geo[$district === '26' ? 'dhaka' : 'gazipur']->id, 'name_en' => $name, ...$more,
    ])->refresh();

    $this->savar = $area('26', 'savar', 'Savar', ['zone' => 'sub_dhaka', 'aliases' => ['Sabhar']]);
    $this->dhanmondi = $area('26', 'dhanmondi', 'Dhanmondi');
    $this->joydebpur = $area('26', 'joydebpur', 'Joydebpur', ['suggested_district_id' => $this->geo['gazipur']->id]);
    $this->tongi = $area('41', 'tongi', 'Tongi');

    $this->zoneOf = fn (AddressArea $area) => app(OrderDeliveryCharges::class)->placeOf($area->refresh())?->zone;
});

it('shows every zone, district and check on one page', function () {
    $this->actingAs($this->admin)->get(route('admin.delivery-settings.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/delivery-settings/index')
            ->where('zones.codes', ['inside_dhaka', 'sub_dhaka', 'outside_dhaka'])
            ->where('zones.areas', ['inside_dhaka' => 2, 'sub_dhaka' => 1, 'outside_dhaka' => 1])
            ->has('zones.districts', 2)
            ->where('zones.districts.0.name.en', 'Dhaka')
            ->where('zones.districts.0.areas', 3)
            ->where('zones.districts.0.apart', 1)
            ->where('zones.issues.district', 1)
            ->where('charges.weight.included_kg', '1')
            ->where('charges.weight.per_kg.0.is_set', false)
            ->where('can.edit', true));
});

it('sends the old delivery charges page to delivery settings', function () {
    $this->actingAs($this->admin)->get(route('admin.delivery-charges.index'))->assertRedirect(route('admin.delivery-settings.index'));
});

it('finds areas by name, old spelling, district, zone, check and status', function (array $filter, array $found) {
    $filter = array_map(fn ($value) => $value === 'gazipur' ? $this->geo['gazipur']->id : $value, $filter);
    $this->dhanmondi->forceFill(['is_active' => false])->save();

    $response = $this->actingAs($this->admin)->getJson(route('admin.delivery-zones.areas', $filter))->assertOk();

    expect(array_column(array_column($response->json('data'), 'name'), 'en'))->toBe($found);
})->with([
    'everything' => [[], ['Dhanmondi', 'Joydebpur', 'Savar', 'Tongi']],
    'a name' => [['search' => 'savar'], ['Savar']],
    'an old spelling' => [['search' => 'sabhar'], ['Savar']],
    'a district\'s name' => [['search' => 'Gazip'], ['Tongi']],
    'a wildcard is only a character' => [['search' => '%'], []],
    'an area and its district, Bangla and English, in any order' => [['search' => 'ঢাকা savar'], ['Savar']],
    'a zone' => [['zone' => 'inside_dhaka'], ['Dhanmondi', 'Joydebpur']],
    'a zone of its own' => [['zone' => 'sub_dhaka'], ['Savar']],
    'a district' => [['district' => 'gazipur'], ['Tongi']],
    'a check' => [['issue' => 'district'], ['Joydebpur']],
    'off' => [['status' => 'off'], ['Dhanmondi']],
]);

it('moves picked areas to a zone, or back to their district\'s, and tells the storefronts', function () {
    Queue::fake([AnnounceDeliveryChanged::class]);

    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.zone'), ['zone' => 'sub_dhaka', 'areas' => [$this->dhanmondi->id, $this->tongi->id]])->assertSessionHasNoErrors();

    expect(($this->zoneOf)($this->dhanmondi))->toBe(DeliveryArea::SubDhaka)
        ->and(($this->zoneOf)($this->tongi))->toBe(DeliveryArea::SubDhaka)
        ->and(AuditLog::query()->where('action', 'address_area.zone_changed')->count())->toBe(2);

    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.zone'), ['zone' => 'district', 'areas' => [$this->dhanmondi->id, $this->savar->id]])->assertSessionHasNoErrors();

    expect(($this->zoneOf)($this->dhanmondi))->toBe(DeliveryArea::InsideDhaka)
        ->and(($this->zoneOf)($this->savar))->toBe(DeliveryArea::InsideDhaka);

    Queue::assertPushed(AnnounceDeliveryChanged::class, 2);
});

it('moves every area a search found, and only those', function () {
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.zone'), [
        'zone' => 'outside_dhaka', 'all' => true, 'filter' => ['district' => $this->geo['dhaka']->id, 'zone' => 'inside_dhaka'],
    ])->assertSessionHasNoErrors();

    expect(($this->zoneOf)($this->dhanmondi))->toBe(DeliveryArea::OutsideDhaka)
        ->and(($this->zoneOf)($this->joydebpur))->toBe(DeliveryArea::OutsideDhaka)
        ->and(($this->zoneOf)($this->savar))->toBe(DeliveryArea::SubDhaka);
});

it('moves districts, and their areas follow unless they have a zone of their own', function () {
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.districts.zone'), [
        'zone' => 'outside_dhaka', 'districts' => [$this->geo['dhaka']->id, $this->geo['gazipur']->id],
    ])->assertSessionHasNoErrors();

    expect(($this->zoneOf)($this->dhanmondi))->toBe(DeliveryArea::OutsideDhaka)
        ->and(($this->zoneOf)($this->savar))->toBe(DeliveryArea::SubDhaka)
        // Gazipur was already there: nothing to record.
        ->and(AuditLog::query()->where('action', 'address_district.zone_changed')->count())->toBe(1);
});

it('moves an area to another district, answering the check, and keeps its id and old name', function () {
    $this->actingAs($this->admin)->patch(route('admin.delivery-zones.areas.update', $this->joydebpur->id), [
        'name_en' => 'Joydevpur', 'name_bn' => 'জয়দেবপুর', 'district' => $this->geo['gazipur']->id, 'is_active' => true,
    ])->assertSessionHasNoErrors();

    $area = $this->joydebpur->refresh();

    expect($area->area_key)->toBe('area:26:joydebpur')
        ->and($area->district_id)->toBe($this->geo['gazipur']->id)
        ->and($area->suggested_district_id)->toBeNull()
        ->and($area->aliases)->toContain('Joydebpur')
        ->and(($this->zoneOf)($area))->toBe(DeliveryArea::OutsideDhaka);
});

it('adds an area, refuses a name its district has, and keeps a checked area as it is', function () {
    $add = fn (string $name) => $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.store'), ['name_en' => $name, 'district' => $this->geo['dhaka']->id, 'zone' => 'sub_dhaka']);

    $add('New Town')->assertSessionHasNoErrors();
    $add('new town')->assertSessionHasErrors('name_en');

    $area = AddressArea::query()->where('name_en', 'New Town')->sole();
    expect($area->area_key)->toBe('area:26:newtown')->and(($this->zoneOf)($area))->toBe(DeliveryArea::SubDhaka);

    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.accept'), ['areas' => [$this->joydebpur->id]])->assertSessionHasNoErrors();
    expect($this->joydebpur->refresh()->suggested_district_id)->toBeNull();
});

it('refuses what is not a zone, a district or an area', function () {
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.zone'), ['zone' => 'moon', 'areas' => [1]])->assertSessionHasErrors('zone');
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.zone'), ['zone' => 'sub_dhaka'])->assertSessionHasErrors('areas');
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.districts.zone'), ['zone' => 'sub_dhaka', 'districts' => [0]])->assertSessionHasErrors('districts.0');
    $this->actingAs($this->admin)->post(route('admin.delivery-zones.areas.store'), ['name_en' => '', 'district' => 0])->assertSessionHasErrors(['name_en', 'district']);
});

it('is closed to staff without the permission, and to partners', function () {
    foreach ([testPlatformStaff(PlatformRole::InventoryManager), testBusinessAccount()->owner] as $outsider) {
        $this->actingAs($outsider)->getJson(route('admin.delivery-zones.areas'))->assertForbidden();
        $this->actingAs($outsider)->post(route('admin.delivery-zones.areas.zone'), ['zone' => 'sub_dhaka', 'areas' => [$this->tongi->id]])->assertForbidden();
        $this->actingAs($outsider)->post(route('admin.delivery-zones.districts.zone'), ['zone' => 'sub_dhaka', 'districts' => [$this->geo['gazipur']->id]])->assertForbidden();
        $this->actingAs($outsider)->post(route('admin.delivery-zones.areas.store'), ['name_en' => 'X', 'district' => $this->geo['dhaka']->id])->assertForbidden();
        $this->actingAs($outsider)->patch(route('admin.delivery-charges.weight'), [])->assertForbidden();
    }

    expect(($this->zoneOf)($this->tongi))->toBe(DeliveryArea::OutsideDhaka);
});

describe('the extra charge per kilogram', function () {
    beforeEach(function () {
        foreach ([[FeeType::CustomerDeliveryInsideDhaka, '80.00'], [FeeType::CustomerDeliverySubDhaka, '100.00'], [FeeType::WebsiteDelivery, '130.00']] as [$type, $amount]) {
            deliveryTestRate($type, $amount);
        }

        $this->set = fn (array $fields = []) => $this->actingAs($this->admin)->patch(route('admin.delivery-charges.weight'), [
            'included_kg' => '1.5', 'default_item_kg' => '0.25',
            'per_kg_inside_dhaka' => '15', 'per_kg_sub_dhaka' => '20.50', 'per_kg_outside_dhaka' => '0', ...$fields,
        ]);
        $this->price = fn (AddressArea $area, int $grams) => app(OrderDeliveryCharges::class)->forLocation($area, Currency::BDT, weightGrams: $grams);
    });

    it('adds nothing until staff set it', function () {
        expect(($this->price)($this->dhanmondi, 90000)->amount->toDecimal())->toBe('80.00');
    });

    it('adds each started kilogram past what the charge covers, at the zone\'s rate', function () {
        ($this->set)()->assertSessionHasNoErrors();

        expect(($this->price)($this->dhanmondi, 1500)->amount->toDecimal())->toBe('80.00')
            ->and(($this->price)($this->dhanmondi, 1501)->amount->toDecimal())->toBe('95.00')
            ->and(($this->price)($this->dhanmondi, 2500)->amount->toDecimal())->toBe('95.00')
            ->and(($this->price)($this->dhanmondi, 4600)->amount->toDecimal())->toBe('140.00')
            ->and(($this->price)($this->savar, 2501)->amount->toDecimal())->toBe('141.00')
            // Outside Dhaka's rate is zero: no extra.
            ->and(($this->price)($this->tongi, 90000)->amount->toDecimal())->toBe('130.00')
            ->and(app(DeliveryWeightSettings::class)->defaultItemGrams())->toBe(250)
            ->and(AuditLog::query()->where('module', 'billing')->exists() || AuditLog::query()->where('module', 'delivery_settings')->exists())->toBeTrue();
    });

    it('refuses what is not a weight or an amount', function () {
        ($this->set)(['included_kg' => '-1'])->assertSessionHasErrors('included_kg');
        ($this->set)(['included_kg' => '1.2345'])->assertSessionHasErrors('included_kg');
        ($this->set)(['per_kg_sub_dhaka' => '-5'])->assertSessionHasErrors('per_kg_sub_dhaka');
        ($this->set)(['per_kg_sub_dhaka' => null])->assertSessionHasErrors('per_kg_sub_dhaka');

        expect(($this->price)($this->dhanmondi, 90000)->amount->toDecimal())->toBe('80.00');
    });
});

it('tells every open storefront when a zone, a charge or the per-kg charge changes', function () {
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    WebsiteWebhookEndpoint::query()->create(['website_id' => $website->id, 'url' => 'https://shop.example/webhooks/banij-api', 'secret' => 'secret-for-tests-123456', 'secret_hint' => '3456', 'is_active' => true]);

    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'sub_dhaka', 'amount' => '110'])->assertSessionHasNoErrors();

    expect(DB::table('webhook_deliveries')->where('website_id', $website->id)->where('event_type', 'website.updated')->count())->toBe(1);
});
