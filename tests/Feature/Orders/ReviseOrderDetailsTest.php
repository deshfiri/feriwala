<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Queries\OrderAddressPlace;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Editing an order's customer, addresses and note from the admin order page
 * (D38). Every edit is one applied revision with a reason; the money never
 * moves; each part answers to its own permission; the order's state decides
 * whether it may be edited at all.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reviseDetailsPayload(Order $order, array $overrides = []): array
{
    return [
        'customer' => [...$order->customer, 'mobile' => '01811112222'],
        'shipping_address' => [...$order->shipping_address, 'line_1' => 'House 12, Road 4, Flat 3B'],
        'reason' => 'Customer called to correct the flat number and phone.',
        // As the page saw it: read from the row, where the default lives.
        'base_revision' => (int) Order::query()->whereKey($order->id)->value('revision_number'),
        'idempotency_key' => (string) Str::uuid(),
        ...$overrides,
    ];
}

function reviseDetailsSuperAdmin(): User
{
    return testPlatformStaff(PlatformRole::SuperAdmin);
}

it('lets a Super Admin correct the customer and the delivery address, as one revision', function () {
    $order = Order::factory()->create();
    $totalBefore = $order->total->toDecimal();

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order->refresh();
    $revision = $order->revisions()->sole();

    expect($order->revision_number)->toBe(1)
        ->and($order->customer['mobile'])->toBe('01811112222')
        ->and($order->shipping_address['line_1'])->toBe('House 12, Road 4, Flat 3B')
        // What it costs and what it is never move.
        ->and($order->total->toDecimal())->toBe($totalBefore)
        ->and($revision->sections)->toBe(['customer', 'addresses'])
        ->and($revision->total_difference->toDecimal())->toBe('0.00')
        ->and($revision->before_snapshot['order']['shipping_address']['line_1'])->not->toBe('House 12, Road 4, Flat 3B')
        ->and($revision->final_snapshot['order']['shipping_address']['line_1'])->toBe('House 12, Road 4, Flat 3B');
});

it('shows the Edit order panel and the revision history on the order page', function () {
    $order = Order::factory()->create();
    $admin = reviseDetailsSuperAdmin();

    $this->actingAs($admin)->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order));

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/show')
            ->where('revision.number', 1)
            ->where('revision.blocker', null)
            ->where('revision.can.edit_customer', true)
            ->where('revision.can.edit_address', true)
            ->where('revision.form.shipping_address.line_1', 'House 12, Road 4, Flat 3B')
            ->missing('revision.form.shipping_address.country')
            ->has('revision.history', 1)
            ->where('revision.history.0.is_current', true)
            ->where('revision.history.0.reason', 'Customer called to correct the flat number and phone.'));
});

it('keeps the customer\'s personal details out of the audit log', function () {
    $order = Order::factory()->create();

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order));

    $log = AuditLog::query()->where('action', 'order.revised')->sole();
    $written = json_encode([$log->before, $log->after], JSON_THROW_ON_ERROR);

    expect($written)->toContain($order->reference)
        ->and($written)->toContain('shipping_address')
        ->and($written)->not->toContain('01811112222')
        ->and($written)->not->toContain('House 12');
});

it('refuses staff who hold only order.edit', function () {
    $order = Order::factory()->create();

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order))
        ->assertForbidden();

    expect($order->refresh()->revision_number)->toBe(0)
        ->and(OrderRevision::query()->count())->toBe(0);
});

it('lets an address permission change the address but not the customer', function () {
    $order = Order::factory()->create();
    $staff = testPlatformStaff(PlatformRole::OrderManager);
    $staff->givePermissionTo('order.edit_address');

    $this->actingAs($staff)
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order))
        ->assertForbidden();

    $this->actingAs($staff)
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
            'customer' => $order->customer,
        ]))
        ->assertSessionHasNoErrors();

    expect($order->refresh()->shipping_address['line_1'])->toBe('House 12, Road 4, Flat 3B')
        ->and($order->customer['mobile'])->not->toBe('01811112222');
});

it('requires a reason, and never fills one in', function () {
    $order = Order::factory()->create();

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, ['reason' => '']))
        ->assertSessionHasErrors('reason');

    expect($order->refresh()->revision_number)->toBe(0);
});

it('refuses an edit made against a version someone else has since changed', function () {
    $order = Order::factory()->create();
    $admin = reviseDetailsSuperAdmin();
    $stale = reviseDetailsPayload($order, ['shipping_address' => [...$order->shipping_address, 'line_1' => 'The stale edit']]);

    $this->actingAs($admin)->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order));

    $this->actingAs($admin)
        ->post(route('admin.orders.revisions.details', $order->public_id), $stale)
        ->assertSessionHasErrors(['revision' => __('orders.revision.refused.revision_changed')]);

    expect($order->refresh()->shipping_address['line_1'])->toBe('House 12, Road 4, Flat 3B');
});

it('applies a repeated submission once', function () {
    $order = Order::factory()->create();
    $admin = reviseDetailsSuperAdmin();
    $payload = reviseDetailsPayload($order);

    $this->actingAs($admin)->post(route('admin.orders.revisions.details', $order->public_id), $payload)->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('admin.orders.revisions.details', $order->public_id), $payload)->assertSessionHasNoErrors();

    expect(OrderRevision::query()->count())->toBe(1)
        ->and($order->refresh()->revision_number)->toBe(1);
});

it('refuses a revision that changes nothing', function () {
    $order = Order::factory()->create();

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
            'customer' => $order->customer,
            'shipping_address' => $order->shipping_address,
        ]))
        ->assertSessionHasErrors(['revision' => __('orders.revision.refused.nothing_changed')]);
});

it('never adds a field the order does not have, nor reaches its identity', function () {
    $order = Order::factory()->create();

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
            'shipping_address' => [...$order->shipping_address, 'line_1' => 'House 12, Road 4, Flat 3B', 'upazila' => 'Invented', 'country' => 'IN'],
            'reference' => 'ORD-REWRITTEN',
        ]))
        ->assertSessionHasNoErrors();

    $order->refresh();

    expect($order->shipping_address)->not->toHaveKey('upazila')
        ->and($order->shipping_address['country'])->toBe('BD')
        ->and($order->reference)->not->toBe('ORD-REWRITTEN');
});

it('refuses to edit an order a courier already holds, and says how to release it', function () {
    $order = Order::factory()->create();
    DB::table('orders')->where('id', $order->id)->update(['courier_status' => OrderCourierStatus::Assigned->value]);
    $admin = reviseDetailsSuperAdmin();

    $this->actingAs($admin)
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order))
        ->assertSessionHasErrors(['revision' => __('orders.revision.refused.courier_booked')]);

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('revision.blocker', 'courier_booked')
            ->where('revision.blocker_message', __('orders.revision.blocked.courier_booked')));
});

it('refuses to edit a cancelled order', function () {
    $order = Order::factory()->create();
    DB::table('orders')->where('id', $order->id)->update(['status' => OrderStatus::Cancelled->value, 'cancelled_at' => now()]);

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order))
        ->assertSessionHasErrors(['revision' => __('orders.revision.refused.closed')]);

    expect($order->refresh()->revision_number)->toBe(0);
});

it('refuses to edit an order kept as the partner\'s own stock, and says so rather than calling it closed', function () {
    $order = Order::factory()->create();
    // As a purchase reaches it: paid, then stored.
    foreach ([OrderStatus::Paid, OrderStatus::Stored] as $status) {
        DB::table('orders')->where('id', $order->id)->update(['status' => $status->value]);
    }
    $admin = reviseDetailsSuperAdmin();

    $this->actingAs($admin)
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order->fresh()))
        ->assertSessionHasErrors(['revision' => __('orders.revision.refused.stored')]);

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('revision.blocker', 'stored')
            ->where('revision.blocker_message', __('orders.revision.blocked.stored')));

    foreach (['en', 'bn'] as $locale) {
        expect(trans()->hasForLocale('orders.revision.blocked.stored', $locale))->toBeTrue()
            ->and(trans()->hasForLocale('orders.revision.refused.stored', $locale))->toBeTrue();
    }
});

describe('the address in the shop\'s format', function () {
    beforeEach(function () {
        $this->geo = deliveryTestDhakaGeography();
        AddressArea::query()->create(['area_key' => 'area:26:savar', 'district_id' => $this->geo['dhaka']->id, 'name_en' => 'Savar', 'zone' => 'sub_dhaka']);
    });

    it('sets the area chosen District → Area, with its names, as the checkout does', function () {
        $order = Order::factory()->create(['shipping_address' => ['name' => 'Jamal Hossain', 'mobile' => '+8801913000003', 'line1' => 'Zindabazar', 'district' => 'Sylhet']]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
                'customer' => $order->customer,
                'shipping_address' => ['area_id' => 'area:26:savar', 'district' => 'typed over', 'mobile' => '+8801712345678'],
            ]))
            ->assertSessionHasNoErrors();

        expect($order->refresh()->shipping_address)->toMatchArray([
            'area_id' => 'area:26:savar',
            'city' => 'Savar',
            'district' => $this->geo['dhaka']->name_en,
            // Not saved before, and part of the checkout's format: added.
            'mobile' => '+8801712345678',
            'line1' => 'Zindabazar',
        ]);
    });

    it('refuses an area that is not on the list', function () {
        $order = Order::factory()->create();

        $this->actingAs(reviseDetailsSuperAdmin())
            ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
                'shipping_address' => ['area_id' => 'area:26:nowhere'],
            ]))
            ->assertSessionHasErrors('shipping_address.area_id');

        expect($order->refresh()->revision_number)->toBe(0);
    });

    it('opens the editor on the saved district and area, with the calling codes', function () {
        $order = Order::factory()->create(['shipping_address' => ['name' => 'Jamal', 'line1' => 'Road 1', 'area_id' => 'area:26:savar']]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('revision.places.shipping_address.area.id', 'area:26:savar')
                ->where('revision.places.shipping_address.district.source_id', $this->geo['dhaka']->source_id)
                ->where('revision.dialling_codes.0.value', 'BD'));
    });

    /*
     * A wholesale order's addresses name the place in words ("Mirpur 10,
     * Dhaka") and carry no area id, so the editor opened with District and
     * Area empty.
     */
    it('opens on the district and area a wholesale order only names', function (array $names, ?string $area) {
        AddressArea::query()->create(['area_key' => 'area:26:mirpur-10', 'district_id' => $this->geo['dhaka']->id, 'name_en' => 'Mirpur 10', 'name_bn' => 'মিরপুর ১০', 'aliases' => ['Mirpur - 10 No'], 'zone' => 'inside_dhaka']);

        $address = ['contact_name' => 'Amir Osman', 'contact_mobile' => '01712345678', 'line_1' => 'Road 1', ...$names];
        $order = Order::factory()->create(['shipping_address' => $address, 'billing_address' => $address]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($area) {
                foreach (['shipping_address', 'billing_address'] as $section) {
                    $page->where("revision.places.{$section}.district.source_id", $this->geo['dhaka']->source_id);
                    $area === null
                        ? $page->where("revision.places.{$section}.area", null)
                        : $page->where("revision.places.{$section}.area.id", $area);
                }
            });
    })->with([
        'the area and the district' => [['area' => 'Mirpur 10', 'city' => 'Dhaka', 'district' => 'Dhaka'], 'area:26:mirpur-10'],
        'the area as the city' => [['area' => null, 'city' => 'Savar', 'district' => 'Dhaka'], 'area:26:savar'],
        'typed another way' => [['area' => ' mirpur-10 ', 'city' => 'DHAKA', 'district' => null], 'area:26:mirpur-10'],
        'another of its names' => [['area' => 'Mirpur 10 No.', 'city' => 'Dhaka', 'district' => 'Dhaka'], 'area:26:mirpur-10'],
        'in Bangla' => [['area' => 'মিরপুর ১০', 'city' => 'ঢাকা', 'district' => 'ঢাকা'], 'area:26:mirpur-10'],
        // Near is not the same place: only the district is filled in.
        'an area not on the list' => [['area' => 'Mirpur', 'city' => 'Dhaka', 'district' => 'Dhaka'], null],
    ]);

    /*
     * Gazipur, Barguna and Noakhali are districts with an area of their own name,
     * and an older address has its union's name before its upazila's.
     */
    it('is not led astray by one name for two places', function (array $names, ?string $area) {
        $gazipur = AddressDistrict::query()->create(['district_id' => $this->geo['gazipur']->id, 'name_en' => 'Gazipur', 'zone' => 'sub_dhaka']);
        $upazila = fn (string $name) => BdLocation::create(['type' => BdLocationType::Upazila, 'parent_id' => $this->geo['gazipur']->id, 'source_id' => Str::random(8), 'source_parent_id' => '41', 'name_en' => $name, 'name_bn' => $name, 'is_active' => true])->id;

        foreach (['Gazipur' => null, 'Tongi' => null, 'Kapasia' => $upazila('Kapasia'), 'Kaliganj' => $upazila('Kaliganj')] as $name => $stands) {
            AddressArea::query()->create(['area_key' => 'area:41:'.Str::slug($name), 'district_id' => $gazipur->district_id, 'name_en' => $name, 'zone' => 'sub_dhaka', 'upazila_id' => $stands]);
        }

        $place = app(OrderAddressPlace::class)->of([...$names, 'district' => 'Gazipur']);

        expect($place['district']['name_en'])->toBe('Gazipur')
            ->and($place['area']['id'] ?? null)->toBe($area);
    })->with([
        // "Joydebpur" is not listed: the district's name beside it is no answer.
        'an area not listed, the district repeated as the city' => [['area' => 'Joydebpur', 'city' => 'Gazipur'], null],
        'an area that is listed, the district repeated' => [['area' => 'Tongi', 'city' => 'Gazipur'], 'area:41:tongi'],
        'nothing but the area with the district\'s name' => [['area' => null, 'city' => 'Gazipur'], 'area:41:gazipur'],
        // A union called Kaliganj in the upazila Kapasia, not the upazila Kaliganj.
        'a union named as another upazila is' => [['area' => 'Kaliganj', 'city' => 'Kapasia'], 'area:41:kapasia'],
        'an upazila on its own' => [['area' => null, 'city' => 'Kaliganj'], 'area:41:kaliganj'],
    ]);

    it('never chooses a place for a new order by its name: that order is priced from it', function () {
        $named = ['name' => 'Jamal', 'line1' => 'Road 1', 'city' => 'Savar', 'district' => 'Dhaka'];
        $places = app(OrderAddressPlace::class);

        expect($places->of($named)['area']['id'])->toBe('area:26:savar')
            ->and($places->of($named, byName: false))->toBeNull()
            ->and($places->of([...$named, 'area_id' => 'area:26:savar'], byName: false)['area']['id'])->toBe('area:26:savar');
    });

    it('lets go of the old place\'s words when another area is picked', function () {
        AddressDistrict::query()->update(['division_en' => 'Dhaka']);
        $order = Order::factory()->create(['shipping_address' => [
            'contact_name' => 'Amir', 'contact_mobile' => '01712345678', 'line_1' => 'Road 1',
            'area' => 'Kotwali', 'upazila' => 'Kotwali', 'union' => 'Ward 3', 'city' => 'Chattogram', 'district' => 'Chattogram', 'division' => 'Chattogram',
        ]]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
                'customer' => $order->customer,
                'shipping_address' => ['area_id' => 'area:26:savar'],
            ]))
            ->assertSessionHasNoErrors();

        // Left in place, the order and its label would read "Kotwali, Savar".
        expect($order->refresh()->shipping_address)->toMatchArray([
            'area_id' => 'area:26:savar', 'city' => 'Savar', 'district' => 'Dhaka', 'division' => 'Dhaka',
            'area' => null, 'upazila' => null, 'union' => null,
            'line_1' => 'Road 1',
        ]);
    });

    it('leaves the place empty when the names are not on the list, or are switched off', function () {
        AddressArea::query()->create(['area_key' => 'area:26:old-town', 'district_id' => $this->geo['dhaka']->id, 'name_en' => 'Old Town', 'zone' => 'inside_dhaka', 'is_active' => false]);

        $order = Order::factory()->create([
            'shipping_address' => ['contact_name' => 'Amir', 'contact_mobile' => '01712345678', 'line_1' => 'Road 1', 'city' => 'Springfield', 'district' => ' '],
            'billing_address' => ['contact_name' => 'Amir', 'contact_mobile' => '01712345678', 'line_1' => 'Road 1', 'area' => 'Old Town', 'district' => 'Dhaka'],
        ]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('revision.places.shipping_address', null)
                ->where('revision.places.billing_address.district.source_id', $this->geo['dhaka']->source_id)
                ->where('revision.places.billing_address.area', null));
    });

    it('never changes a place that was only looked up, until somebody picks one', function () {
        $order = Order::factory()->create(['shipping_address' => ['contact_name' => 'Amir', 'contact_mobile' => '01712345678', 'line_1' => 'Road 1', 'city' => 'Savar', 'district' => 'Dhaka']]);

        $this->actingAs(reviseDetailsSuperAdmin())
            ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
                'customer' => $order->customer,
                'shipping_address' => ['line_1' => 'Road 2'],
            ]))
            ->assertSessionHasNoErrors();

        expect($order->refresh()->shipping_address)
            ->toMatchArray(['line_1' => 'Road 2', 'city' => 'Savar', 'district' => 'Dhaka'])
            ->not->toHaveKey('area_id');
    });
});

it('saves a wholesale customer\'s corrected name where the order keeps it', function () {
    $order = Order::factory()->create();

    expect($order->customer)->toHaveKey('contact_name')->not->toHaveKey('name');

    $this->actingAs(reviseDetailsSuperAdmin())
        ->post(route('admin.orders.revisions.details', $order->public_id), reviseDetailsPayload($order, [
            'customer' => ['contact_name' => 'Amir Osman'],
            'shipping_address' => $order->shipping_address,
        ]))
        ->assertSessionHasNoErrors();

    expect($order->refresh()->customer)
        ->toHaveKey('contact_name', 'Amir Osman')
        ->not->toHaveKey('name');
});
