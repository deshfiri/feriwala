<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderNote;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The admin order list's tabs, filters and sorting, its quick-view drawer, and
 * staff notes on an order (§18.4, P6-7).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
});

function adminOrderListOrder(array $attributes = []): Order
{
    return Order::factory()->create(['business_account_id' => test()->account->id, ...$attributes]);
}

function adminOrderListMove(Order $order, OrderStatus $to): Order
{
    if ($to === OrderStatus::OnHold) {
        $order->forceFill(['held_at' => now(), 'hold_reason' => 'Held for review.']);
    }

    if ($to === OrderStatus::Cancelled) {
        $order->forceFill(['cancelled_at' => now(), 'cancellation_reason' => 'Cancelled in a test.']);
    }

    $order->moveTo($to, new StatusChange(reason: 'Test move.'), OrderStatusChangeSource::Staff);

    return $order->refresh();
}

function adminOrderListLine(Order $order, string $sku, string $name): OrderItem
{
    return OrderItem::create([
        'order_id' => $order->id,
        'line_number' => 1,
        'sku' => $sku,
        'product_name' => $name,
        'quantity' => 1,
        'currency_code' => 'BDT',
        'unit_price' => Money::fromDecimal('100.00'),
        'line_subtotal' => Money::fromDecimal('100.00'),
        'line_total' => Money::fromDecimal('100.00'),
        'created_at' => now(),
    ]);
}

it('gives every stage exactly one tab, beside "All"', function () {
    $stages = array_values(array_filter(array_map(fn (AdminOrderTab $tab) => $tab->stage(), AdminOrderTab::cases())));

    expect($stages)->toHaveCount(count(OrderStage::cases()))
        ->and(array_unique(array_map(fn (OrderStage $stage) => $stage->value, $stages)))->toHaveCount(count(OrderStage::cases()))
        ->and(AdminOrderTab::All->stage())->toBeNull();
});

it('counts each tab and shows only that tab\'s orders', function () {
    $waiting = adminOrderListOrder();
    $held = adminOrderListMove(adminOrderListOrder(), OrderStatus::OnHold);
    $cancelled = adminOrderListMove(adminOrderListOrder(), OrderStatus::Cancelled);
    adminOrderListOrder(['status' => OrderStatus::Draft]);

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/index')
            ->where('filters.tab', 'all')
            ->has('orders.data', 4)
            ->where('counts.all', 4)
            // A draft is not yet placed, so it waits with the pending ones.
            ->where('counts.pending', 2)
            ->where('counts.on_hold', 1)
            ->where('counts.cancelled', 1)
            ->where('counts.delivered', 0));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'pending']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 2)
            ->where('orders.data', fn ($rows) => collect($rows)->pluck('reference')->contains($waiting->reference)
                && collect($rows)->every(fn ($row) => $row['stage'] === 'pending'))
            // The counts ignore the tab itself: they say what each tab would show.
            ->where('counts.on_hold', 1));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'on_hold']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $held->reference));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'cancelled']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $cancelled->reference));
});

it('offers only the statuses each section is managed by, with how many, each under its home tab', function () {
    adminOrderListOrder();
    adminOrderListOrder();
    adminOrderListOrder(['status' => OrderStatus::Draft]);
    adminOrderListMove(adminOrderListOrder(), OrderStatus::OnHold);
    adminOrderListMove(adminOrderListOrder(), OrderStatus::Cancelled);
    // Already being packed, and still reading Payment pending: Processing's, not Pending's.
    $packing = adminOrderListOrder(['fulfillment_status' => OrderFulfillmentStatus::Processing]);
    expect($packing->refresh()->stage)->toBe(OrderStage::Processing);

    // "All": every section's statuses some order has, by tab, none that nobody
    // has, each counting only the orders in its own section.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index'))
        ->assertInertia(fn (Assert $page) => $page->where('statuses', [
            ['value' => 'draft', 'count' => 1, 'group' => 'pending'],
            ['value' => 'payment_pending', 'count' => 2, 'group' => 'pending'],
            ['value' => 'on_hold', 'count' => 1, 'group' => 'on_hold'],
            ['value' => 'cancelled', 'count' => 1, 'group' => 'cancelled'],
        ]));

    // And choosing one finds what it counted.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['status' => 'payment_pending']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 2)
            ->where('orders.data', fn ($rows) => ! collect($rows)->pluck('reference')->contains($packing->reference)));

    // A tab offers only its own statuses.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'pending']))
        ->assertInertia(fn (Assert $page) => $page->where('statuses', [
            ['value' => 'draft', 'count' => 1, 'group' => 'pending'],
            ['value' => 'payment_pending', 'count' => 2, 'group' => 'pending'],
        ]));

    // Processing holds the packing order, yet Payment pending is not a status it is managed by.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'processing']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 1)
            ->where('statuses', []));

    // The status chosen stays offered, even when no order in the tab has it.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['tab' => 'cancelled', 'status' => 'refunded']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 0)
            ->where('statuses', [
                ['value' => 'cancelled', 'count' => 1, 'group' => 'cancelled'],
                ['value' => 'refunded', 'count' => 0, 'group' => 'cancelled'],
            ]));

    // Narrowed by the other filters, like the tab counts.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['search' => 'nobody-has-this']))
        ->assertInertia(fn (Assert $page) => $page->where('statuses', []));
});

it('calls each order source by the same plain name on the staff and partner panels', function (string $locale) {
    app()->setLocale($locale);

    // Owner, 2026-12-26: Website, Connected store, Wholesale, Exchange; one word on both panels.
    expect(__('orders.admin.sources.website'))->toBe(__('orders.unified.sources.website'))
        ->and(__('orders.admin.sources.external'))->toBe(__('orders.unified.sources.external'))
        ->and(__('orders.admin.sources.erp_wholesale'))->toBe(__('orders.unified.sources.wholesale'))
        // "ERP" is a planning word, and the partner's shop is not Banij's own site.
        ->and(__('orders.admin.sources.erp_wholesale'))->not->toContain('ERP')->not->toContain('ইআরপি')
        ->and(__('orders.unified.sources.website'))->not->toContain('Banij')->not->toContain('বণিজ');
})->with(['en', 'bn']);

it('offers only the sources some order came from, keeping the one chosen', function () {
    adminOrderListOrder();
    Order::factory()->fromStorefront()->create(['business_account_id' => $this->account->id]);

    // Owner, 2026-12-26: no Manual, API or Admin while no order has them.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index'))
        ->assertInertia(fn (Assert $page) => $page->where('sources', ['erp_wholesale', 'website']));

    // A source in the address that no order has still shows as chosen.
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['source' => OrderSource::ManualEntry->value]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 0)
            ->where('sources', ['erp_wholesale', 'website', 'manual']));
});

it('gives every status a home tab', function () {
    $tabs = array_map(fn (AdminOrderTab $tab) => $tab->value, AdminOrderTab::cases());

    foreach (OrderStatus::cases() as $status) {
        expect($tabs)->toContain($status->homeStage()->value);
    }
});

it('narrows the tab counts by the other filters', function () {
    $other = testBusinessAccount(AccountStatus::Active);
    adminOrderListOrder();
    Order::factory()->create(['business_account_id' => $other->id]);

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['search' => $other->name]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 1)
            ->where('counts.all', 1)
            ->where('counts.pending', 1));
});

it('finds an order however its reference, its customer\'s names or their mobile are typed', function () {
    $order = adminOrderListOrder(['customer' => ['contact_name' => 'Karim Uddin', 'mobile' => '+8801712345678']]);
    adminOrderListOrder(['customer' => ['contact_name' => 'Salma Akter', 'mobile' => '+8801898765432']]);

    foreach ([strtolower(str_replace('-', '', $order->reference)), 'uddin karim', '01712-345678'] as $search) {
        $this->actingAs($this->manager)
            ->get(route('admin.orders.index', ['search' => $search]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.reference', $order->reference));
    }
});

it('finds an order by an exact SKU or any part of a product name', function () {
    $panjabi = adminOrderListOrder();
    adminOrderListLine($panjabi, 'SKU-PANJABI-NAVY', 'Cotton Panjabi — Navy');
    $other = adminOrderListOrder();
    adminOrderListLine($other, 'SKU-BOTTLE', 'Steel Bottle');

    foreach (['SKU-PANJABI-NAVY', 'panjabi'] as $product) {
        $this->actingAs($this->manager)
            ->get(route('admin.orders.index', ['product' => $product]))
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $panjabi->reference));
    }

    // A wildcard typed into the box is a character, not "everything".
    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['product' => '%']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 0));
});

it('filters by payment state and by when the order was placed', function () {
    $recent = adminOrderListOrder(['placed_at' => now()->subDay()]);
    adminOrderListOrder(['placed_at' => now()->subDays(10)]);

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['payment' => 'awaiting']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 2)->where('orders.data.0.payment', 'awaiting'));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['payment' => 'paid']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 0));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['from' => now()->subDays(3)->toDateString(), 'to' => now()->toDateString()]))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $recent->reference));
});

it('sorts by a column it allows and ignores one it does not', function () {
    $small = adminOrderListOrder(['subtotal' => Money::fromDecimal('100.00'), 'total' => Money::fromDecimal('100.00')]);
    $large = adminOrderListOrder(['subtotal' => Money::fromDecimal('900.00'), 'total' => Money::fromDecimal('900.00')]);

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['sort' => 'total', 'direction' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.reference', $small->reference)
            ->where('orders.data.1.reference', $large->reference));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['sort' => 'total', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page->where('orders.data.0.reference', $large->reference));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['sort' => 'id; drop table orders', 'tab' => 'nonsense', 'payment' => 'nonsense']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', null)
            ->where('filters.tab', 'all')
            ->where('filters.payment', null)
            ->has('orders.data', 2));
});

it('opens an order\'s quick view with its lines, payment and step panel', function () {
    $order = adminOrderListOrder();
    adminOrderListLine($order, 'SKU-QUICK', 'Quick view product');

    $this->actingAs($this->manager)
        ->getJson(route('admin.orders.quick-view', $order->public_id))
        ->assertOk()
        ->assertJsonPath('order.reference', $order->reference)
        ->assertJsonPath('order.status', 'payment_pending')
        ->assertJsonPath('order.lines.0.sku', 'SKU-QUICK')
        ->assertJsonPath('order.payment.status', 'draft')
        ->assertJsonPath('can.add_note', true)
        ->assertJsonPath('urls.show', route('admin.orders.show', $order->public_id))
        ->assertJsonStructure(['order_steps' => ['timeline', 'urls', 'can'], 'revision' => ['blocker', 'can', 'form']]);
});

it('refuses the quick view to staff without order.view, and to a business', function () {
    $order = adminOrderListOrder();

    $this->actingAs(testPlatformStaff(PlatformRole::ReportViewer))
        ->getJson(route('admin.orders.quick-view', $order->public_id))
        ->assertForbidden();

    $this->actingAs($this->account->owner)
        ->getJson(route('admin.orders.quick-view', $order->public_id))
        ->assertForbidden();

    $this->actingAs($this->manager)
        ->getJson(route('admin.orders.quick-view', '01ARZ3NDEKTSV4RRFFQ69G5FAV'))
        ->assertNotFound();
});

it('lets staff who may act on an order leave a note, recorded and audited', function () {
    $order = adminOrderListOrder();

    $this->actingAs($this->manager)
        ->postJson(route('admin.orders.notes.store', $order->public_id), ['body' => '  Customer asked to deliver after 5pm.  '])
        ->assertCreated()
        ->assertJsonPath('note.body', 'Customer asked to deliver after 5pm.')
        ->assertJsonPath('note.author', $this->manager->name);

    $note = OrderNote::query()->sole();

    expect($note->order_id)->toBe($order->id)
        ->and($note->author_id)->toBe($this->manager->id)
        ->and(DB::table('audit_logs')->where('action', 'order.note_added')->where('auditable_id', $order->id)->exists())->toBeTrue();

    $this->actingAs($this->manager)
        ->getJson(route('admin.orders.quick-view', $order->public_id))
        ->assertJsonPath('order.notes.0.body', 'Customer asked to deliver after 5pm.');
});

it('refuses an empty note and a note from staff who may only look', function () {
    $order = adminOrderListOrder();

    $this->actingAs($this->manager)
        ->postJson(route('admin.orders.notes.store', $order->public_id), ['body' => '   '])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');

    $this->actingAs(testPlatformStaff(PlatformRole::CourierManager))
        ->postJson(route('admin.orders.notes.store', $order->public_id), ['body' => 'Not mine to add.'])
        ->assertForbidden();

    expect(OrderNote::query()->count())->toBe(0);
});

it('never changes or deletes a note once written', function () {
    $order = adminOrderListOrder();
    $note = OrderNote::create(['order_id' => $order->id, 'author_id' => $this->manager->id, 'body' => 'First.', 'created_at' => now()]);

    expect(fn () => $note->update(['body' => 'Rewritten.']))->toThrow(LogicException::class)
        ->and(fn () => $note->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('order_notes')->where('id', $note->id)->update(['body' => 'Rewritten.']))->toThrow(QueryException::class);
});

function adminOrderListShopOrder(string $mobile): Order
{
    $account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
    $website = Website::factory()->forAccount($account)->active()->create();
    $customer = WebsiteCustomer::create(['website_id' => $website->id, 'mobile' => $mobile, 'name' => 'Rahim']);

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'business_account_id' => $account->id,
        'website_id' => $website->id,
        'website_customer_id' => $customer->id,
        'storefront_order_reference' => 'SF-'.$mobile,
        'placed_by' => null,
        'cart_id' => null,
        'customer' => ['customer_id' => $customer->public_id, 'name' => 'Rahim', 'mobile' => $mobile, 'is_guest' => true],
    ]);
}

function adminOrderListCourierSaid(string $mobile, int $total, int $delivered): void
{
    CourierCustomerCheck::query()->create([
        'mobile_hash' => app(RiskFingerprint::class)->of(RiskListKind::Mobile, $mobile),
        'provider' => 'steadfast',
        'records' => [[
            'courier' => 'steadfast', 'total' => $total, 'delivered' => $delivered,
            'returned' => $total - $delivered, 'success_rate' => null, 'rating' => null, 'reports' => 0,
        ]],
        'checked_at' => now(),
    ]);
}

it('shows each customer\'s courier success rate out of a hundred, and nothing for one never checked', function () {
    $trusted = adminOrderListShopOrder('+8801711111111');
    $risky = adminOrderListShopOrder('+8801722222222');
    $unknown = adminOrderListShopOrder('+8801733333333');
    adminOrderListCourierSaid('+8801711111111', 20, 19);
    adminOrderListCourierSaid('+8801722222222', 10, 4);

    $rows = collect($this->actingAs($this->manager)
        ->get(route('admin.orders.index'))
        ->assertOk()
        ->inertiaProps('orders.data'))
        ->keyBy('id');

    expect($rows[$trusted->public_id]['success_rate'])->toBe(['rate' => 95, 'parcels' => 20, 'tone' => 'success'])
        // Below the courier-success limit the risk check flags (60 by default).
        ->and($rows[$risky->public_id]['success_rate'])->toBe(['rate' => 40, 'parcels' => 10, 'tone' => 'danger'])
        ->and($rows[$unknown->public_id]['success_rate'])->toBeNull();
});

it('lets the quick view assign a line\'s source and open the customer\'s fraud check', function () {
    $order = adminOrderListShopOrder('+8801711111111');
    adminOrderListLine($order, 'SKU-SOURCE', 'Sourced product');

    $this->actingAs($this->manager)
        ->getJson(route('admin.orders.quick-view', $order->public_id))
        ->assertOk()
        ->assertJsonPath('order.lines.0.allocations', [])
        ->assertJsonPath('order.lines.0.remaining_quantity', 1)
        ->assertJsonPath('order.lines.0.can_allocate', true)
        ->assertJsonPath('urls.customer_history', route('admin.orders.customer-history.show', $order->public_id));

    // A wholesale order has a business, not a shop customer to check.
    $this->actingAs($this->manager)
        ->getJson(route('admin.orders.quick-view', adminOrderListOrder()->public_id))
        ->assertJsonPath('urls.customer_history', null);
});
