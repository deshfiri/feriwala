<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderCustomerDetails;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The partner panel's orders, laid out like Banij staff's: the stage with the
 * exact status beneath it, a "View" drawer on every row, and "Edit order" —
 * the customer's details and address only — until the order reaches
 * processing. Only ever the account's own orders.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->owner = $this->account->owner;
});

function partnerEditOrder(BusinessAccount $account, array $attributes = []): Order
{
    $website = Website::factory()->forAccount($account)->active()->create();
    $buyer = WebsiteCustomer::create([
        'website_id' => $website->id,
        'mobile' => '+88017'.random_int(10000000, 99999999),
        'name' => 'Ayesha Rahman',
    ]);

    return Order::factory()->create([
        'business_account_id' => $account->id,
        'source' => OrderSource::Website,
        'website_id' => $website->id,
        'website_customer_id' => $buyer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'placed_by' => null,
        'cart_id' => null,
        'status' => OrderStatus::New,
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function partnerEditPayload(Order $order, array $overrides = []): array
{
    return [
        'customer' => [...$order->customer, 'mobile' => '01811112222'],
        'shipping_address' => [...$order->shipping_address, 'line_1' => 'House 12, Road 4, Flat 3B'],
        'reason' => 'Customer called to correct the flat number and phone.',
        'base_revision' => (int) Order::query()->whereKey($order->id)->value('revision_number'),
        'idempotency_key' => (string) Str::uuid(),
        ...$overrides,
    ];
}

describe('editing an order', function () {
    it('lets the owner correct the customer and address before processing, as one revision', function () {
        $order = partnerEditOrder($this->account);
        $totalBefore = $order->total->toDecimal();

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $order->public_id), partnerEditPayload($order, [
                // A note meant for Banij staff is never the partner's to write.
                'internal_note' => 'sneaky',
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $order->refresh();
        $revision = $order->revisions()->sole();

        expect($order->customer['mobile'])->toBe('01811112222')
            ->and($order->shipping_address['line_1'])->toBe('House 12, Road 4, Flat 3B')
            ->and($order->total->toDecimal())->toBe($totalBefore)
            ->and($revision->requested_by)->toBe($this->owner->id)
            ->and($revision->internal_note)->toBeNull()
            ->and($revision->total_difference->toDecimal())->toBe('0.00');
    });

    it('allows editing while the order is confirmed but not yet processing', function () {
        $order = partnerEditOrder($this->account, ['status' => OrderStatus::Confirmed]);

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $order->public_id), partnerEditPayload($order))
            ->assertSessionHasNoErrors();

        expect($order->refresh()->revision_number)->toBe(1);
    });

    it('refuses once the order has reached processing', function () {
        $order = partnerEditOrder($this->account, ['status' => OrderStatus::Processing]);

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $order->public_id), partnerEditPayload($order))
            ->assertSessionHasErrors(['revision' => __('orders.revision.refused.account_window_closed')]);

        expect($order->refresh()->revision_number)->toBe(0)
            ->and($order->revisions()->count())->toBe(0);
    });

    it('never lets the name, mobile number or address be left empty', function (array $change, string $field) {
        $order = partnerEditOrder($this->account);
        $before = $order->customer;

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $order->public_id), partnerEditPayload($order, $change))
            ->assertSessionHasErrors($field);

        expect($order->refresh()->customer)->toEqual($before)
            ->and($order->revision_number)->toBe(0);
    })->with([
        'the customer\'s name' => [['customer' => ['contact_name' => '', 'business_name' => '  ']], 'customer.contact_name'],
        'the mobile number' => [['customer' => ['mobile' => '']], 'customer.mobile'],
        'the address' => [['shipping_address' => ['line_1' => ' ']], 'shipping_address.line_1'],
        'the recipient\'s mobile' => [['shipping_address' => ['contact_mobile' => '']], 'shipping_address.contact_mobile'],
    ]);

    it('needs a reason', function () {
        $order = partnerEditOrder($this->account);

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $order->public_id), partnerEditPayload($order, ['reason' => 'typo']))
            ->assertSessionHasErrors('reason');
    });

    it('never reaches another account\'s order', function () {
        $theirs = partnerEditOrder(testBusinessAccount(AccountStatus::Active));

        $this->actingAs($this->owner)
            ->post(route('store-orders.details', $theirs->public_id), partnerEditPayload($theirs))
            ->assertNotFound();

        expect($theirs->refresh()->revision_number)->toBe(0);
    });

    it('offers Edit order on the order page only while it is open', function () {
        $open = partnerEditOrder($this->account);
        $processing = partnerEditOrder($this->account, ['status' => OrderStatus::Processing]);

        $this->actingAs($this->owner)
            ->get(route('websites.orders.show', [$open->website->public_id, $open->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('websites/order')
                ->where('editor.can_edit', true)
                ->where('editor.url', route('store-orders.details', $open->public_id))
                ->where('stage.label', $open->stage->label())
                // The same Progress steps and customer card Banij staff see.
                ->has('progress.steps', 7)
                ->where('progress.next_action', null)
                ->where('customer_card.name', OrderCustomerDetails::of($open)['name']));

        $this->actingAs($this->owner)
            ->get(route('websites.orders.show', [$processing->website->public_id, $processing->public_id]))
            ->assertInertia(fn (Assert $page) => $page->where('editor.can_edit', false));
    });
});

describe('the orders list and View drawer', function () {
    it('shows the exact status beneath the stage on every row', function () {
        $order = partnerEditOrder($this->account);

        $this->actingAs($this->owner)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $order->public_id)
                ->where('orders.data.0.status_detail', OrderStatus::New->label()));
    });

    it('shows the stage first on a website\'s own order list, with the exact status', function () {
        $order = partnerEditOrder($this->account);

        $this->actingAs($this->owner)
            ->get(route('websites.orders.index', $order->website->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.stage_label', $order->stage->label())
                ->where('orders.data.0.status', OrderStatus::New->value));
    });

    it('opens the View drawer for the account\'s own order, with Edit while it is open', function () {
        $order = partnerEditOrder($this->account);

        $this->actingAs($this->owner)
            ->getJson(route('orders.quick-view', ['kind' => 'website', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.number', $order->reference)
            ->assertJsonPath('data.status_detail', OrderStatus::New->label())
            ->assertJsonPath('data.editor.can_edit', true)
            ->assertJsonPath('data.cancel_url', route('store-orders.cancel', $order->public_id))
            // The order's own page is on the Orders page, not inside the website (D68).
            ->assertJsonPath('data.href', route('store-orders.show', $order->public_id));
    });

    it('offers neither Edit nor Cancel in the drawer once the order is being processed, and says why', function () {
        $order = partnerEditOrder($this->account, ['status' => OrderStatus::Processing]);

        $this->actingAs($this->owner)
            ->getJson(route('orders.quick-view', ['kind' => 'website', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.editor.can_edit', false)
            ->assertJsonPath('data.editor.closed_message', __('orders.revision.refused.account_window_closed'))
            ->assertJsonPath('data.cancel_url', null);
    });

    it('never opens another account\'s order in the drawer', function () {
        $theirs = partnerEditOrder(testBusinessAccount(AccountStatus::Active));

        $this->actingAs($this->owner)
            ->getJson(route('orders.quick-view', ['kind' => 'website', 'order' => $theirs->public_id]))
            ->assertNotFound();
    });

    it('opens an external store\'s order read-only', function () {
        $order = externalStoreRecordOrder(externalStoreConnected($this->account));

        $this->actingAs($this->owner)
            ->getJson(route('orders.quick-view', ['kind' => 'external', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.kind', 'external')
            ->assertJsonPath('data.editor', null);
    });
});

/*
 * The account's own wholesale order (D68): the same "Edit order" — where it
 * goes and the note, never what it costs — until the order reaches processing,
 * and the same step-by-step progress as a storefront order's page.
 */
describe('editing a wholesale order', function () {
    it('lets the owner correct the delivery address and note of a paid order, as one revision', function () {
        $order = Order::factory()->create(['business_account_id' => $this->account->id, 'status' => OrderStatus::Paid]);
        $totalBefore = $order->total->toDecimal();

        $this->actingAs($this->owner)
            ->post(route('wholesale.orders.details', $order->public_id), [
                'shipping_address' => [...$order->shipping_address, 'line_1' => 'Shop 4, Market Road'],
                'customer_note' => 'Call before delivery.',
                'reason' => 'Our shop moved to the market road.',
                'base_revision' => 0,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $order->refresh();

        expect($order->shipping_address['line_1'])->toBe('Shop 4, Market Road')
            ->and($order->customer_note)->toBe('Call before delivery.')
            ->and($order->total->toDecimal())->toBe($totalBefore)
            ->and($order->revisions()->sole()->requested_by)->toBe($this->owner->id);
    });

    it('never lets the contact name, mobile number or delivery address be left empty', function (array $change, string $field) {
        $order = Order::factory()->create(['business_account_id' => $this->account->id, 'status' => OrderStatus::Paid]);

        $this->actingAs($this->owner)
            ->post(route('wholesale.orders.details', $order->public_id), [
                ...$change,
                'reason' => 'Clearing a detail from the order.',
                'base_revision' => 0,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors($field);

        expect($order->refresh()->revisions()->count())->toBe(0);
    })->with([
        'the contact name' => [['shipping_address' => ['contact_name' => '']], 'shipping_address.contact_name'],
        'the contact mobile' => [['shipping_address' => ['contact_mobile' => ' ']], 'shipping_address.contact_mobile'],
        'the address' => [['shipping_address' => ['line_1' => '']], 'shipping_address.line_1'],
        'the customer\'s mobile' => [['customer' => ['mobile' => '']], 'customer.mobile'],
    ]);

    it('refuses once the order has reached processing', function () {
        $order = Order::factory()->create(['business_account_id' => $this->account->id, 'status' => OrderStatus::Processing]);

        $this->actingAs($this->owner)
            ->post(route('wholesale.orders.details', $order->public_id), [
                'customer_note' => 'Too late.',
                'reason' => 'Trying after packing began.',
                'base_revision' => 0,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors(['revision' => __('orders.revision.refused.account_window_closed')]);

        expect($order->refresh()->revisions()->count())->toBe(0);
    });

    it('never reaches another account\'s wholesale order', function () {
        $other = testBusinessAccount(AccountStatus::Active);
        $order = Order::factory()->create(['business_account_id' => $other->id, 'status' => OrderStatus::Paid]);

        $this->actingAs($this->owner)
            ->post(route('wholesale.orders.details', $order->public_id), [
                'customer_note' => 'Not mine.',
                'reason' => 'Trying another account.',
                'base_revision' => 0,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertNotFound();
    });

    it('shows the order with its step-by-step progress and the edit form', function () {
        $order = Order::factory()->create(['business_account_id' => $this->account->id, 'status' => OrderStatus::Paid]);

        $this->actingAs($this->owner)
            ->get(route('wholesale.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('wholesale/orders/show')
                ->has('timeline.steps')
                ->where('timeline.next_action', null)
                ->where('editor.can_edit', true)
                ->where('editor.url', route('wholesale.orders.details', $order->public_id)));
    });
});
