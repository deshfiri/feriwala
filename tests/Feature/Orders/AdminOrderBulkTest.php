<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderPrint;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Courier/ShipmentLabelFixtures.php';

/*
 * The order list's bulk actions (§18.4): the same named step for many orders,
 * their invoices and labels printed and noted, and the packing-desk scan
 * station that takes a step for each order it scans.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
    $this->looker = testPlatformStaff(PlatformRole::CourierManager);

    $account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
    $this->website = Website::factory()->forAccount($account)->active()->create();
});

function adminOrderBulkShopOrder(OrderStatus $status): Order
{
    $website = test()->website;
    $customer = WebsiteCustomer::create(['website_id' => $website->id, 'mobile' => '+88017'.random_int(10000000, 99999999), 'name' => 'Rahim']);

    $order = Order::factory()->create([
        'source' => OrderSource::Website,
        'status' => $status,
        'business_account_id' => $website->business_account_id,
        'website_id' => $website->id,
        'website_customer_id' => $customer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'placed_by' => null,
        'cart_id' => null,
        'customer' => ['name' => 'Rahim', 'mobile' => $customer->mobile, 'is_guest' => true],
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'line_number' => 1,
        'sku' => 'SKU-BULK',
        'product_name' => 'Bulk product',
        'quantity' => 2,
        'currency_code' => 'BDT',
        'unit_price' => Money::fromDecimal('500.00'),
        'line_subtotal' => Money::fromDecimal('1000.00'),
        'line_total' => Money::fromDecimal('1000.00'),
        'created_at' => now(),
    ]);

    return $order;
}

/**
 * A Storefront order at the given step whose parcel is booked and labelled —
 * what "Packed" waits for (D50).
 */
function adminOrderBulkLabelledOrder(OrderStatus $status): Order
{
    Storage::fake('public');
    Storage::fake('private');
    shipmentLabelEnableSteadfast();

    $warehouse = shipmentLabelWarehouse();
    $order = shipmentLabelOrder(null, ['status' => $status]);
    shipmentLabelLine($order, $warehouse);
    $shipment = shipmentLabelManual($order, tracking: 'MAN-'.Str::upper(Str::random(6)));

    expect($shipment->refresh()->currentLabel)->not->toBeNull();

    return $order->refresh();
}

describe('bulk status update', function () {
    it('takes the step for each order that is ready, and says why the others were not moved', function () {
        $new = adminOrderBulkShopOrder(OrderStatus::New);
        $already = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $packing = adminOrderBulkShopOrder(OrderStatus::Packing);

        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), [
                'orders' => [$new->public_id, $already->public_id, $packing->public_id],
                'step' => 'confirm',
                'note' => 'Called each customer.',
            ])
            ->assertRedirect()
            ->assertInertiaFlash('bulk_result.changed', 1)
            ->assertInertiaFlash('bulk_result.unchanged', 1)
            ->assertInertiaFlash('bulk_result.refused.0.reference', $packing->reference);

        expect($new->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($already->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($packing->refresh()->status)->toBe(OrderStatus::Packing)
            ->and($new->statusHistory()->latest('id')->first()->reason)->toBe('Called each customer.')
            ->and(AuditLog::query()->where('action', 'order.bulk_step')->value('after'))->toMatchArray(['step' => 'confirm', 'changed' => 1]);
    });

    it('says it in one notification: where they went, and each order left behind with the reason', function () {
        $new = adminOrderBulkShopOrder(OrderStatus::New);
        $already = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $packing = adminOrderBulkShopOrder(OrderStatus::Packing);

        $confirm = fn (array $orders) => $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['orders' => array_map(fn (Order $order) => $order->public_id, $orders), 'step' => 'confirm']);

        $confirm([$new, $already, $packing])
            ->assertInertiaFlash('toast.type', 'warning')
            ->assertInertiaFlash('toast.message', '1 order moved to Confirmed, 1 already there, 1 not moved');

        $told = session(SessionKey::FLASH_DATA);

        expect($told['toast']['details'])->toBe([$packing->reference.' — '.$told['bulk_result']['refused'][0]['reason']]);

        // Nothing refused: only what happened, and no list.
        $confirm([adminOrderBulkShopOrder(OrderStatus::New), adminOrderBulkShopOrder(OrderStatus::New)])
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', '2 orders moved to Confirmed')
            ->assertInertiaFlash('toast.details', []);

        // Nothing to do is not a success, and nothing moved is an error.
        $confirm([$already])
            ->assertInertiaFlash('toast.type', 'info')
            ->assertInertiaFlash('toast.message', 'No orders moved, 1 already there');
        $confirm([$packing])
            ->assertInertiaFlash('toast.type', 'error')
            ->assertInertiaFlash('toast.message', '1 order not moved');
    });

    it('names the stage every order went to, or the next step when they differ', function () {
        $new = adminOrderBulkShopOrder(OrderStatus::New);
        $confirmed = adminOrderBulkShopOrder(OrderStatus::New);

        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['steps' => [$new->public_id => 'confirm']])
            ->assertInertiaFlash('toast.message', '1 order moved to Confirmed');

        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['steps' => [$confirmed->public_id => 'confirm', $new->public_id => 'mark_packed']])
            ->assertInertiaFlash('toast.message', '1 order moved to its next step, 1 not moved');
    });

    it('moves nothing twice when the same request is sent again', function () {
        $order = adminOrderBulkLabelledOrder(OrderStatus::Packing);

        foreach ([1, 0] as $changed) {
            $this->actingAs($this->manager)
                ->post(route('admin.orders.bulk.steps'), ['orders' => [$order->public_id], 'step' => 'mark_packed'])
                ->assertInertiaFlash('bulk_result.changed', $changed);
        }

        expect($order->statusHistory()->where('new_status', OrderStatus::ReadyForPickup->value)->count())->toBe(1);
    });

    it('never calls an order packed without a booked, labelled parcel: it books first, and says why when it cannot', function () {
        $order = adminOrderBulkShopOrder(OrderStatus::Processing);

        // No courier set up here, so the booking it tries first is refused, in words.
        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['orders' => [$order->public_id], 'step' => 'mark_packed'])
            ->assertInertiaFlash('bulk_result.changed', 0)
            ->assertInertiaFlash('bulk_result.refused.0.reference', $order->reference);

        expect($order->refresh()->status)->toBe(OrderStatus::Processing);
    });

    it('packs a labelled order straight from Processing, through Packing, on the record', function () {
        $order = adminOrderBulkLabelledOrder(OrderStatus::Processing);

        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['orders' => [$order->public_id], 'step' => 'mark_packed'])
            ->assertInertiaFlash('bulk_result.changed', 1);

        expect($order->refresh()->status)->toBe(OrderStatus::ReadyForPickup)
            ->and($order->stage)->toBe(OrderStage::Packed)
            ->and($order->statusHistory()->pluck('new_status')->map(fn ($status) => $status instanceof OrderStatus ? $status->value : $status)->all())
            ->toContain('packing', 'ready_for_pickup');
    });

    it('refuses each order to staff who may only look, and the whole request to a business', function () {
        $order = adminOrderBulkShopOrder(OrderStatus::New);

        $this->actingAs($this->looker)
            ->post(route('admin.orders.bulk.steps'), ['orders' => [$order->public_id], 'step' => 'confirm'])
            ->assertInertiaFlash('bulk_result.refused.0.reason', __('orders.admin.bulk.not_allowed'));

        expect($order->refresh()->status)->toBe(OrderStatus::New);

        $this->actingAs(testBusinessAccount(AccountStatus::Active)->owner)
            ->post(route('admin.orders.bulk.steps'), ['orders' => [$order->public_id], 'step' => 'confirm'])
            ->assertForbidden();
    });

    it('moves each order only to its own next step, never two at once', function () {
        $new = adminOrderBulkShopOrder(OrderStatus::New);
        $confirmed = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        // "Move to Processing" waits for the booked, labelled parcel (D50).
        testLabelledParcel($confirmed);
        $skipper = adminOrderBulkShopOrder(OrderStatus::New);

        $send = fn () => $this->actingAs($this->manager)->post(route('admin.orders.bulk.steps'), [
            'steps' => [
                $new->public_id => 'confirm',
                $confirmed->public_id => 'start_processing',
                // Two steps ahead of where it is: refused, not walked to.
                $skipper->public_id => 'start_packing',
            ],
        ]);

        $send()
            ->assertInertiaFlash('bulk_result.changed', 2)
            ->assertInertiaFlash('bulk_result.refused.0.reference', $skipper->reference)
            ->assertInertiaFlash('bulk_result.refused.0.reason', __('orders.admin.bulk.not_next', ['step' => __('store_orders.actions.confirm')]));

        expect($new->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($confirmed->refresh()->status)->not->toBe(OrderStatus::Confirmed)
            ->and($skipper->refresh()->status)->toBe(OrderStatus::New);

        // The same request again moves nothing twice.
        $send()->assertInertiaFlash('bulk_result.changed', 0);

        expect($new->refresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('lists each order with the one step it can take next', function () {
        adminOrderBulkShopOrder(OrderStatus::New);

        $this->actingAs($this->manager)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.data.0.next_step.key', 'confirm'));
    });

    it('refuses more orders than one request may carry, and an unknown step', function () {
        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['orders' => array_fill(0, 101, (string) Str::ulid()), 'step' => 'confirm'])
            ->assertSessionHasErrors('orders');

        $this->actingAs($this->manager)
            ->post(route('admin.orders.bulk.steps'), ['orders' => [(string) Str::ulid()], 'step' => 'ship_it'])
            ->assertSessionHasErrors('step');
    });
});

describe('invoice printing', function () {
    it('prints each selected order\'s invoice with its barcode, and notes the printing', function () {
        $first = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $second = adminOrderBulkShopOrder(OrderStatus::Packing);

        $response = $this->actingAs($this->manager)
            ->get(route('admin.orders.invoices.print', ['orders' => [$first->public_id, $second->public_id], 'size' => 'a4']))
            ->assertOk()
            ->assertSee($first->reference)
            ->assertSee($second->reference)
            ->assertSee('SKU-BULK')
            ->assertSee('size: A4', false)
            ->assertHeader('Cache-Control', 'no-store, private');

        expect(substr_count((string) $response->getContent(), '<section class="invoice'))->toBe(2)
            // One barcode per invoice (the panel's own icon is not one).
            ->and(substr_count((string) $response->getContent(), 'preserveAspectRatio="none"'))->toBe(2)
            ->and(OrderPrint::query()->where('kind', 'invoice')->pluck('order_id')->sort()->values()->all())->toBe([$first->id, $second->id]);
    });

    it('filters the list by whether the invoice was printed', function () {
        $printed = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $waiting = adminOrderBulkShopOrder(OrderStatus::Confirmed);

        $this->actingAs($this->manager)->get(route('admin.orders.invoices.print', ['orders' => [$printed->public_id]]))->assertOk();
        $this->actingAs($this->manager)->get(route('admin.orders.invoices.print', ['orders' => [$printed->public_id]]))->assertOk();

        $this->actingAs($this->manager)
            ->get(route('admin.orders.index', ['printing' => 'invoice_unprinted']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.printing', 'invoice_unprinted')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $waiting->public_id));

        $this->actingAs($this->manager)
            ->get(route('admin.orders.index', ['printing' => 'invoice_printed']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $printed->public_id)
                // The list no longer shows how often each was printed.
                ->missing('orders.data.0.printed'));
    });

    it('answers not found when no selected order exists, and refuses a business', function () {
        $this->actingAs($this->manager)
            ->get(route('admin.orders.invoices.print', ['orders' => [(string) Str::ulid()]]))
            ->assertNotFound();

        $this->actingAs(testBusinessAccount(AccountStatus::Active)->owner)
            ->get(route('admin.orders.invoices.print', ['orders' => [adminOrderBulkShopOrder(OrderStatus::New)->public_id]]))
            ->assertForbidden();
    });

    it('never changes or deletes a printing once noted', function () {
        $order = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $this->actingAs($this->manager)->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]));

        expect(fn () => DB::table('order_prints')->update(['kind' => 'label']))->toThrow(QueryException::class)
            ->and(fn () => DB::table('order_prints')->delete())->toThrow(QueryException::class);
    });

    it('heads a store order\'s invoice with the Partner\'s shop, and ends it "Powered by" Banij\'s logo', function () {
        $this->website->forceFill([
            'name' => 'Rupkotha Fashion',
            'contact_address' => '12 Lake Road, Dhanmondi',
            'contact_phone' => '01711000111',
            'contact_email' => 'hello@rupkotha.example',
        ])->save();
        $order = adminOrderBulkShopOrder(OrderStatus::Confirmed);

        $html = (string) $this->actingAs($this->manager)
            ->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]))
            ->assertOk()
            ->assertSee('data-brand="store"', false)
            ->assertSee('Rupkotha Fashion')
            ->assertSee('12 Lake Road, Dhanmondi')
            ->assertSee('01711000111')
            ->assertSee('hello@rupkotha.example')
            ->getContent();

        expect($html)->toMatch('/data-field="powered-by">\s*<span>Powered by<\/span>\s*<img class="powered__logo" src="data:image\/png;base64,/')
            // A computer-generated invoice: no signature line.
            ->and($html)->toContain(__('orders.invoice.computer_generated'))
            ->and(strpos($html, 'data-field="powered-by"'))->toBeGreaterThan(strpos($html, 'data-field="computer-generated"'));
    });

    it('heads a wholesale order\'s invoice with Banij\'s own brand, and no "Powered by"', function () {
        config(['company.address' => 'Banij House, Tejgaon, Dhaka', 'company.phone' => '09600000000']);
        $order = Order::factory()->create(['business_account_id' => $this->website->business_account_id]);

        $this->actingAs($this->manager)
            ->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]))
            ->assertOk()
            ->assertSee('data-brand="banij"', false)
            ->assertSee('<img class="brand__logo" src="data:image/png;base64,', false)
            ->assertSee(config('app.name'))
            ->assertSee('Banij House, Tejgaon, Dhaka')
            ->assertSee('09600000000')
            ->assertDontSee('data-field="powered-by"', false);
    });
});

describe('the print panel', function () {
    it('offers the paper sizes, copies and a print button above the invoices, none of it printed', function () {
        $order = adminOrderBulkShopOrder(OrderStatus::Confirmed);

        $html = (string) $this->actingAs($this->manager)
            ->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id], 'size' => 'a4']))
            ->assertOk()
            ->assertSee('data-print-panel', false)
            ->assertSee('data-print-copies', false)
            ->assertSee('data-print-now', false)
            ->assertSee('1 invoice')
            ->getContent();

        expect($html)->toMatch('/aria-current="true" data-size-option="A4"/')
            ->and($html)->toMatch('/aria-current="false" data-size-option="Letter"/')
            // Letter and A4 only: no A5.
            ->and($html)->not->toContain('data-size-option="A5"')
            ->and($html)->toContain('.print-panel, .print-panel__copy-marker { display: none !important; }')
            // No label to print yet: no link to one.
            ->and($html)->not->toContain('data-field="print-switch"');
    });

    it('links the invoices and the labels of the same orders to each other', function () {
        $order = adminOrderBulkLabelledOrder(OrderStatus::Packing);

        $this->actingAs($this->looker)
            ->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]))
            ->assertOk()
            ->assertSee('data-field="print-switch"', false)
            ->assertSee(route('admin.orders.labels.print', ['orders' => [$order->public_id]]), false);

        $this->actingAs($this->looker)
            ->get(route('admin.orders.labels.print', ['orders' => [$order->public_id], 'size' => '3x3']))
            ->assertOk()
            ->assertSee('data-print-panel', false)
            ->assertSee('1 shipping label')
            ->assertSee('aria-current="true" data-size-option="3 × 3 in"', false)
            ->assertSee(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]), false);
    });
});

describe('search by parcel', function () {
    it('finds an order by its parcel\'s tracking ID or consignment ID', function () {
        Storage::fake('public');
        Storage::fake('private');
        shipmentLabelEnableSteadfast();
        $warehouse = shipmentLabelWarehouse();
        $order = shipmentLabelOrder();
        shipmentLabelLine($order, $warehouse);
        $shipment = shipmentLabelManual($order, tracking: 'TRK-FIND-9911');
        DB::table('shipments')->where('id', $shipment->id)->update(['external_id' => 'CN-7788']);
        shipmentLabelOrder();

        foreach (['TRK-FIND-9911', 'find-99', 'CN-7788'] as $term) {
            $this->actingAs($this->manager)
                ->get(route('admin.orders.index', ['search' => $term]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('orders.data', 1)
                    ->where('orders.data.0.id', $order->public_id));
        }
    });
});

describe('sections', function () {
    it('separates store orders from wholesale orders, each section with its count', function () {
        $store = adminOrderBulkShopOrder(OrderStatus::Confirmed);
        $wholesale = Order::factory()->create(['business_account_id' => $this->website->business_account_id]);

        $this->actingAs($this->manager)
            ->get(route('admin.orders.storefront'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.section', 'store')
                ->where('section_counts', ['all' => 2, 'store' => 1, 'wholesale' => 1])
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $store->public_id));

        $this->actingAs($this->manager)
            ->get(route('admin.orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $wholesale->public_id));

        // Each list has its own address; the older ?section= addresses move there.
        expect(route('admin.orders.storefront', absolute: false))->toBe('/admin/orders/storefront')
            ->and(route('admin.orders.wholesale', absolute: false))->toBe('/admin/orders/wholesale');

        $this->actingAs($this->manager)
            ->get('/admin/orders?section=store&search=SF')
            ->assertRedirect(route('admin.orders.storefront', ['search' => 'SF']));

        $this->actingAs($this->manager)
            ->get(route('admin.orders.index', ['section' => 'everything']))
            ->assertRedirect(route('admin.orders.index'));

        $this->actingAs($this->manager)
            ->get(route('admin.orders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.section', null)
                ->has('orders.data', 2));
    });
});

describe('label printing', function () {
    beforeEach(function () {
        Storage::fake('public');
        Storage::fake('private');
        shipmentLabelEnableSteadfast();
        $this->warehouse = shipmentLabelWarehouse();
    });

    it('prepares the selected orders\' labels and prints them, saying which have no parcel', function () {
        $site = shipmentLabelStorefront();
        $booked = shipmentLabelOrder($site);
        shipmentLabelLine($booked, $this->warehouse);
        $shipment = shipmentLabelManual($booked, tracking: 'MAN-BULK-1');
        $unbooked = shipmentLabelOrder($site, ['status' => OrderStatus::Packing]);

        $answer = $this->actingAs($this->looker)
            ->postJson(route('admin.orders.bulk.labels'), ['orders' => [$booked->public_id, $unbooked->public_id]])
            ->assertOk()
            ->assertJsonPath('ready', 1)
            ->assertJsonPath('refused.0.reference', $unbooked->reference)
            ->json();

        expect($shipment->refresh()->currentLabel)->not->toBeNull();

        $this->actingAs($this->looker)
            ->get($answer['url'])
            ->assertOk()
            ->assertSee('MAN-BULK-1');

        expect(OrderPrint::query()->where('kind', 'label')->pluck('order_id')->all())->toBe([$booked->id]);
    });

    it('offers a label only once the courier has booked the parcel', function () {
        $site = shipmentLabelStorefront();
        $booked = shipmentLabelOrder($site);
        shipmentLabelLine($booked, $this->warehouse);
        shipmentLabelManual($booked, tracking: 'MAN-BULK-2');
        $waiting = shipmentLabelOrder($site);
        shipmentLabelLine($waiting, $this->warehouse);
        $parcel = shipmentLabelManual($waiting, tracking: 'MAN-BULK-3');
        // The booking has not come back from the courier yet: no code of its own.
        DB::table('shipments')->where('id', $parcel->id)->update(['tracking_number' => null, 'external_id' => null]);

        $this->actingAs($this->looker)
            ->get(route('admin.orders.storefront'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data', fn ($rows) => collect($rows)->firstWhere('id', $booked->public_id)['parcel_booked'] === true
                    && collect($rows)->firstWhere('id', $waiting->public_id)['parcel_booked'] === false));

        $this->actingAs($this->looker)
            ->postJson(route('admin.orders.bulk.labels'), ['orders' => [$waiting->public_id]])
            ->assertOk()
            ->assertJsonPath('ready', 0)
            ->assertJsonPath('url', null)
            ->assertJsonPath('refused.0.reason', __('orders.admin.bulk.not_booked'));
    });
});

describe('search box as a scanner', function () {
    it('names the one order a scanned reference, tracking or consignment id belongs to', function () {
        Storage::fake('public');
        Storage::fake('private');
        $order = shipmentLabelOrder(shipmentLabelStorefront());
        shipmentLabelLine($order, shipmentLabelWarehouse());
        shipmentLabelManual($order, tracking: 'TRACK-SCAN-9');

        foreach ([strtolower($order->reference), ' TRACK-SCAN-9 '] as $code) {
            $this->actingAs($this->manager)
                ->getJson(route('admin.orders.lookup', ['code' => $code]))
                ->assertOk()
                ->assertJsonPath('order.id', $order->public_id)
                ->assertJsonPath('order.reference', $order->reference);
        }
    });

    it('names nothing for a code no order has, and moves nothing', function () {
        $order = adminOrderBulkShopOrder(OrderStatus::New);

        $this->actingAs($this->manager)
            ->getJson(route('admin.orders.lookup', ['code' => 'NOPE-123']))
            ->assertOk()
            ->assertJsonPath('order', null)
            ->assertJsonPath('matches', 0);

        expect($order->refresh()->status)->toBe(OrderStatus::New);
    });

    it('is closed to a business', function () {
        $this->actingAs(testBusinessAccount(AccountStatus::Active)->owner)
            ->getJson(route('admin.orders.lookup', ['code' => 'ORD-1']))
            ->assertForbidden();
    });
});
