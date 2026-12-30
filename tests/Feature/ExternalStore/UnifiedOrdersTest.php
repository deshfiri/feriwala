<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\Enums\ExternalStoreStatus;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Every order a business has (D29) — its websites, its connected stores, its
 * wholesale purchases — each still what it is, and nobody else's. Storefront
 * orders and wholesale orders are two separate lists, never mixed (D68).
 */

beforeEach(function () {
    $this->account = externalStoreAccount();
    $this->owner = $this->account->owner;
    $this->store = externalStoreConnected($this->account);
});

function unifiedOrdersWebsiteOrder(BusinessAccount $account, string $customer = 'Ayesha Rahman'): Order
{
    $website = Website::factory()->forAccount($account)->active()->create(['name' => 'Ayesha Fashion']);
    $buyer = WebsiteCustomer::create([
        'website_id' => $website->id,
        'mobile' => '+88017'.random_int(10000000, 99999999),
        'name' => $customer,
    ]);

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'business_account_id' => $account->id,
        'website_id' => $website->id,
        'website_customer_id' => $buyer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'placed_by' => null,
        'cart_id' => null,
        'customer' => ['name' => $customer, 'mobile' => $buyer->mobile],
    ]);
}

describe('the list', function () {
    it('shows website, external and wholesale orders together under All orders, each marked with its source', function () {
        $website = unifiedOrdersWebsiteOrder($this->account);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);
        $external = externalStoreRecordOrder($this->store);

        $this->actingAs($this->owner)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/index')
                ->where('filters.section', null)
                ->where('section_counts', ['all' => 3, 'store' => 2, 'wholesale' => 1])
                ->has('orders.data', 3)
                ->where('orders.total', 3)
                ->where('orders.data', fn ($rows) => collect($rows)->pluck('kind')->sort()->values()->all() === ['external', 'website', 'wholesale'])
                ->where('orders.data', fn ($rows) => collect($rows)->firstWhere('id', $external->public_id)['href'] === route('orders.external.show', $external->public_id))
                ->where('orders.data', fn ($rows) => collect($rows)->firstWhere('id', $website->public_id)['store'] === 'Ayesha Fashion'));

        $this->actingAs($this->owner)
            ->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.section', 'wholesale')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $wholesale->public_id)
                ->where('orders.data.0.kind', 'wholesale'));
    });

    it('keeps store orders and wholesale orders in separate lists', function () {
        $website = unifiedOrdersWebsiteOrder($this->account);
        $external = externalStoreRecordOrder($this->store);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);

        $this->actingAs($this->owner)
            ->get(route('orders.storefront'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.section', 'store')
                ->has('orders.data', 2)
                ->where('orders.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$website->public_id, $external->public_id])->sort()->values()->all()));

        $this->actingAs($this->owner)
            ->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $wholesale->public_id));

        // An unknown section shows all orders.
        $this->actingAs($this->owner)
            ->get(route('orders.index', ['section' => 'everything']))
            ->assertRedirect(route('orders.index'));

        // A source from the other list is dropped.
        $this->actingAs($this->owner)
            ->get(route('orders.storefront', ['source' => 'wholesale']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.source', null)
                ->has('orders.data', 2));
    });

    it('gives each list and each order its own address, and moves the older addresses there', function () {
        $website = unifiedOrdersWebsiteOrder($this->account);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);

        expect(route('orders.storefront', absolute: false))->toBe('/orders/storefront')
            ->and(route('orders.wholesale', absolute: false))->toBe('/orders/wholesale')
            ->and(route('store-orders.show', $website->public_id, false))->toBe('/orders/storefront/'.$website->public_id)
            ->and(route('wholesale.orders.show', $wholesale->public_id, false))->toBe('/orders/wholesale/'.$wholesale->public_id);

        $this->actingAs($this->owner)
            ->get('/orders?section=store&status=pending')
            ->assertRedirect(route('orders.storefront', ['status' => 'pending']));

        $this->actingAs($this->owner)
            ->get('/orders?section=wholesale')
            ->assertRedirect(route('orders.wholesale'));

        $this->actingAs($this->owner)
            ->get('/store-orders/'.$website->public_id)
            ->assertRedirect(route('store-orders.show', $website->public_id));

        $this->actingAs($this->owner)
            ->get('/wholesale/orders/'.$wholesale->public_id)
            ->assertRedirect(route('wholesale.orders.show', $wholesale->public_id));
    });

    it('shows a wholesale order\'s delivery number with its courier success rate, like a storefront order', function () {
        // The buyer's own number on the order, as a wholesale order records it.
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);
        CourierCustomerCheck::query()->create([
            'mobile_hash' => app(RiskFingerprint::class)->of(RiskListKind::Mobile, '+88'.$wholesale->customer['mobile']),
            'provider' => 'steadfast',
            'records' => [[
                'courier' => 'steadfast', 'total' => 20, 'delivered' => 19,
                'returned' => 1, 'success_rate' => null, 'rating' => null, 'reports' => 0,
            ]],
            'checked_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $wholesale->public_id)
                ->where('orders.data.0.success_rate', ['rate' => 95, 'parcels' => 20, 'tone' => 'success']));
    });

    it('offers buying wholesale, to a business whose package allows it', function () {
        $this->actingAs($this->owner)
            ->get(route('orders.wholesale'))
            // The one Products catalogue, not a second wholesale-only list.
            ->assertInertia(fn (Assert $page) => $page->where('create_urls.wholesale', route('catalog.index')));
    });

    it('shows nothing of storefronts to a business that only buys at wholesale', function () {
        $buyer = testAccountWithPackageFeatures([
            PackageFeature::WholesaleEnabled->value => '1',
            PackageFeature::PartnerSellingEnabled->value => '0',
        ], AccountStatus::Active);
        $wholesale = Order::factory()->create(['business_account_id' => $buyer->id]);

        // All orders and Storefront orders both lead to the one list there is, filters kept.
        $this->actingAs($buyer->owner)
            ->get(route('orders.index', ['status' => 'pending', 'source' => 'website']))
            ->assertRedirect(route('orders.wholesale', ['status' => 'pending']));
        $this->actingAs($buyer->owner)
            ->get(route('orders.storefront'))
            ->assertRedirect(route('orders.wholesale'));

        $this->actingAs($buyer->owner)
            ->get(route('orders.wholesale'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sells_to_customers', false)
                ->where('account.sellsToCustomers', false)
                ->where('create_urls.wholesale', route('catalog.index'))
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $wholesale->public_id));
    });

    it('keeps the storefront list for a business that sells', function () {
        $this->actingAs($this->owner)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sells_to_customers', true)
                ->where('account.sellsToCustomers', true));
    });

    it('lists no customer orders from before once the package only buys, and still opens each', function () {
        $former = testAccountWithPackageFeatures([
            PackageFeature::PartnerSellingEnabled->value => '0',
        ], AccountStatus::Active);
        $order = unifiedOrdersWebsiteOrder($former);
        Website::query()->whereKey($order->website_id)->toBase()->update(['status' => WebsiteStatus::Closed->value]);

        $this->actingAs($former->owner)
            ->get(route('orders.index'))
            ->assertRedirect(route('orders.wholesale'));
        $this->actingAs($former->owner)
            ->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sells_to_customers', false)
                ->has('orders.data', 0));

        $this->actingAs($former->owner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.repeat', false));
    });

    it('shows and filters an order of Banij\'s by its stage, the same words the admin list uses', function () {
        $website = unifiedOrdersWebsiteOrder($this->account);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);

        $this->actingAs($this->owner)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data', fn ($rows) => collect($rows)->firstWhere('id', $website->public_id)['stage'] === $website->refresh()->stage->value
                    && collect($rows)->firstWhere('id', $website->public_id)['status_label'] === $website->stage->label()));

        $this->actingAs($this->owner)
            ->get(route('orders.wholesale', ['status' => $wholesale->refresh()->stage->value]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data', fn ($rows) => collect($rows)->pluck('id')->contains($wholesale->public_id)
                    && collect($rows)->every(fn ($row) => $row['stage'] === $wholesale->stage->value)));
    });

    it('counts the orders at each stage under the other filters, for the same tiles the admin list has', function () {
        unifiedOrdersWebsiteOrder($this->account);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);
        // A stage's word, and a status only the store's own platform uses.
        externalStoreRecordOrder($this->store, ['status' => 'cancelled']);
        externalStoreRecordOrder($this->store, ['id' => 2, 'order_number' => 'SECOND-77', 'status' => 'draft']);
        Order::factory()->create();

        $expected = Order::query()->where('business_account_id', $this->account->id)->get()->countBy(fn (Order $order) => $order->stage->value);

        $this->actingAs($this->owner)
            ->get(route('orders.index', ['status' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('tabs', AdminOrderTab::board())
                // The tile chosen narrows the list, never the other tiles' counts.
                ->where('counts.all', 4)
                ->where('counts.cancelled', 1 + ($expected['cancelled'] ?? 0))
                ->where('counts.'.$wholesale->refresh()->stage->value, $expected[$wholesale->stage->value])
                ->missing('counts.draft'));

        $this->actingAs($this->owner)
            ->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page->where('counts.all', 1)->where('counts.cancelled', 0));
    });

    it('shows no other business\'s orders, of any kind', function () {
        $other = externalStoreAccount();
        unifiedOrdersWebsiteOrder($other);
        Order::factory()->create(['business_account_id' => $other->id]);
        externalStoreRecordOrder(externalStoreConnected($other, 'other.example.com'));

        $mine = externalStoreRecordOrder($this->store);

        $this->actingAs($this->owner)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $mine->public_id));
    });

    it('filters by source, store and status, and searches by number and customer, on the server', function () {
        unifiedOrdersWebsiteOrder($this->account, 'Ayesha Rahman');
        externalStoreRecordOrder($this->store, ['status' => 'delivered']);
        externalStoreRecordOrder($this->store, ['id' => 2, 'order_number' => 'SECOND-77', 'status' => 'cancelled', 'customer' => ['name' => 'Rafi Ahmed']]);

        $count = fn (array $query) => $this->actingAs($this->owner)->get(route('orders.index', $query))->viewData('page')['props']['orders']['total'];

        expect($count(['source' => 'external']))->toBe(2)
            ->and($count(['source' => 'website']))->toBe(1)
            ->and($count(['store' => 'external:'.$this->store->public_id]))->toBe(2)
            ->and($count(['status' => 'cancelled']))->toBe(1)
            ->and($count(['search' => 'second-77']))->toBe(1)
            ->and($count(['search' => 'rafi']))->toBe(1)
            ->and($count(['search' => 'Ayesha']))->toBe(1);
    });

    it('finds an order by its number without dashes, the customer\'s names in any order, or their mobile as typed', function () {
        $order = unifiedOrdersWebsiteOrder($this->account, 'Ayesha Rahman');
        unifiedOrdersWebsiteOrder($this->account, 'Rafi Ahmed');
        $local = substr($order->customer['mobile'], 3);

        $count = fn (string $search) => $this->actingAs($this->owner)->get(route('orders.index', ['search' => $search]))->viewData('page')['props']['orders']['total'];

        expect($count(strtolower(str_replace('-', '', $order->reference))))->toBe(1)
            ->and($count('rahman ayesha'))->toBe(1)
            ->and($count(substr($local, 0, 5).'-'.substr($local, 5)))->toBe(1);
    });

    it('ignores a sort column it does not know', function () {
        externalStoreRecordOrder($this->store);

        $this->actingAs($this->owner)
            ->get(route('orders.index', ['sort' => 'id; drop table orders', 'direction' => 'sideways']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'placed_at')->where('filters.direction', 'desc'));
    });

    it('is closed to a member without order access', function () {
        $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

        $this->actingAs($staff)->get(route('orders.index'))->assertForbidden();
    });

    it('is open to a manager', function () {
        $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();

        $this->actingAs($manager)->get(route('orders.index'))->assertOk();
    });
});

describe('the export', function () {
    it('exports only this business\'s orders, with formulas neutralised', function () {
        externalStoreRecordOrder($this->store, ['customer' => ['name' => '=HYPERLINK("http://evil")']]);
        externalStoreRecordOrder(externalStoreConnected(externalStoreAccount(), 'other.example.com'), ['order_number' => 'THEIRS-1']);

        $response = $this->actingAs($this->owner)->get(route('orders.export'));

        $csv = $response->assertOk()->streamedContent();

        // The mark first, without which a spreadsheet garbles a Bangla name.
        expect($csv)->toStartWith("\xEF\xBB\xBF")
            ->toContain('DF-2026-001234')
            ->not->toContain('THEIRS-1')
            ->toContain("'=HYPERLINK");
    });
});

describe('an external order', function () {
    it('shows the order as the store reported it, with its history', function () {
        $order = externalStoreRecordOrder($this->store);

        $this->actingAs($this->owner)
            ->get(route('orders.external.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/external')
                ->where('order.number', 'DF-2026-001234')
                ->where('order.store.name', 'Khalid Fashion')
                ->where('order.totals.total.amount', '960.00')
                ->where('order.lines.0.sku', 'DF-A1B2C3')
                ->where('order.customer.phone', '01700000000')
                ->has('timeline', 1)
                ->where('timeline.0.type', 'imported')
                ->where('timeline.0.source', 'external_store')
                ->where('timeline.0.new', 'confirmed'));
    });

    it('offers no way to change it: the store stays the source of truth', function (string $method) {
        $order = externalStoreRecordOrder($this->store);

        $this->actingAs($this->owner)
            ->call($method, route('orders.external.show', $order->public_id), ['source_status' => 'cancelled'])
            ->assertMethodNotAllowed();

        expect($order->refresh()->source_status)->toBe('confirmed');
    })->with(['POST', 'PUT', 'PATCH', 'DELETE']);

    it('is not found for another business', function () {
        $theirs = externalStoreRecordOrder(externalStoreConnected(externalStoreAccount(), 'other.example.com'));

        $this->actingAs($this->owner)->get(route('orders.external.show', $theirs->public_id))->assertNotFound();
    });

    it('stays readable after its store is disconnected', function () {
        $order = externalStoreRecordOrder($this->store);
        $this->store->forceFill(['api_key' => null, 'api_secret' => null, 'webhook_secret' => null, 'disconnected_at' => now()]);
        $this->store->status = ExternalStoreStatus::Disconnected;
        $this->store->save();

        $this->actingAs($this->owner)->get(route('orders.external.show', $order->public_id))->assertOk();
    });
});

describe('a website order\'s history', function () {
    it('names the partner\'s own people and never a Banij staff member or an internal note', function () {
        $order = unifiedOrdersWebsiteOrder($this->account);
        $staffMember = User::factory()->create(['name' => 'Platform Operator']);

        $order->recordStatusChange(null, $order->status, new StatusChange(
            actorId: $staffMember->id,
            internalNote: 'Customer looked suspicious',
            publicNote: 'Order received.',
        ), ['source' => OrderStatusChangeSource::Staff->value, 'notification_status' => 'not_required']);

        $response = $this->actingAs($this->owner)
            ->get(route('websites.orders.show', [$order->website->public_id, $order->public_id]));

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('history.0.source', 'staff')
                ->where('history.0.actor', null)
                ->where('history.0.description', 'Order received.'));

        expect($response->getContent())
            ->not->toContain('Customer looked suspicious')
            ->not->toContain('Platform Operator');
    });
});
