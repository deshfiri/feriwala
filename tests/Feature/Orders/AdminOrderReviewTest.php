<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\VerificationCodes;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The platform's review of orders (§18.4, §18.5).
 *
 * Staff who hold `order.view` read every order, with what the buyer's own page
 * leaves out: why an order is held, the staff notes on its timeline. Cancelling
 * one nobody has paid for is `order.edit`, takes a reason, and is audited. Owning
 * a business is never a way in — not for the order's own buyer, and not for staff
 * who also trade on the platform.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->karim = testBusinessAccount(AccountStatus::Active);
    $this->rahim = testBusinessAccount(AccountStatus::Active);
});

/**
 * An order held for review after its payment settled, with a staff note.
 */
function adminOrderHeld(Order $order): Order
{
    $order->forceFill(['held_at' => now(), 'hold_reason' => 'The payment settled, but the stock could not be committed. HOLD-DETAIL']);
    $order->moveTo(
        OrderStatus::OnHold,
        new StatusChange(reason: 'Stock could not be committed.', internalNote: 'INTERNAL-HOLD-NOTE', publicNote: 'orders.notes.held'),
        OrderStatusChangeSource::PaymentGateway,
    );

    return $order->refresh();
}

it('lists every account\'s orders to an order manager, held orders first', function () {
    $waiting = Order::factory()->create(['business_account_id' => $this->karim->id]);
    $held = adminOrderHeld(Order::factory()->create(['business_account_id' => $this->rahim->id, 'placed_at' => now()->subDay()]));

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/index')
            ->has('orders.data', 2)
            ->where('orders.data.0.reference', $held->reference)
            ->where('orders.data.0.needs_attention', true)
            ->where('orders.data.1.reference', $waiting->reference)
            ->where('orders.data.1.account', $this->karim->name));
});

it('filters by status and finds an order by reference or business', function () {
    $held = adminOrderHeld(Order::factory()->create(['business_account_id' => $this->rahim->id]));
    Order::factory()->create(['business_account_id' => $this->karim->id]);

    $manager = testPlatformStaff(PlatformRole::OrderManager);

    $this->actingAs($manager)
        ->get(route('admin.orders.index', ['status' => 'on_hold']))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $held->reference));

    $this->actingAs($manager)
        ->get(route('admin.orders.index', ['search' => $this->karim->name]))
        ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.account', $this->karim->name));
});

it('shows staff why an order is held and the notes the buyer never sees', function () {
    $order = adminOrderHeld(Order::factory()->create(['business_account_id' => $this->karim->id]));

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.orders.show', $order->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/show')
            ->where('order.status', 'on_hold')
            ->where('order.hold_reason', 'The payment settled, but the stock could not be committed. HOLD-DETAIL')
            ->where('order.history.0.new_status', 'on_hold')
            ->where('order.history.0.internal_note', 'INTERNAL-HOLD-NOTE')
            ->where('order.history.0.source', 'payment_gateway')
            // Let go on, or cancelled: either ends the hold (found 2026-12-16).
            ->where('can.cancel', true));
});

it('shows staff the order\'s delivery charge and the rest of its breakdown', function () {
    $order = Order::factory()->create([
        'business_account_id' => $this->karim->id,
        'subtotal' => Money::fromDecimal('3400.00'),
        'delivery' => Money::fromDecimal('60.00'),
        'total' => Money::fromDecimal('3460.00'),
    ]);

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.orders.show', $order->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.totals.subtotal.amount', '3400.00')
            ->where('order.totals.delivery.amount', '60.00')
            ->where('order.totals.total.amount', '3460.00')
            ->where('order.totals.discount', null)
            ->where('order.totals.tax', null)
            ->where('order.totals.cod_fee', null));
});

it('links each line to its catalogue product for staff who may open it, and only then', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);
    $product = websiteTestProduct();
    $order->items()->create([
        'line_number' => 1, 'product_id' => $product->id, 'sku' => $product->sku, 'product_name' => $product->name,
        'quantity' => 1, 'currency_code' => 'BDT', 'unit_price' => Money::fromDecimal('100.00'),
        'line_subtotal' => Money::fromDecimal('100.00'), 'line_total' => Money::fromDecimal('100.00'),
    ]);

    $withCatalogue = testPlatformStaff(PlatformRole::OrderManager);
    $withCatalogue->givePermissionTo(PermissionCatalogue::name(PermissionModule::Catalog, PermissionAction::View));
    $withoutCatalogue = testPlatformStaff(PlatformRole::OrderManager);
    expect(CatalogPolicy::canViewAny($withoutCatalogue))->toBeFalse();

    $line = fn ($user) => $this->actingAs($user)->get(route('admin.orders.show', $order->public_id))->assertOk();

    $line($withCatalogue)->assertInertia(fn (Assert $page) => $page
        ->where('order.lines.0.product_url', route('admin.catalog.products.edit', $product->public_id)));
    $line($withoutCatalogue)->assertInertia(fn (Assert $page) => $page->where('order.lines.0.product_url', null));

    $product->delete();
    $line($withCatalogue)->assertInertia(fn (Assert $page) => $page->where('order.lines.0.product_url', null));
});

it('sends a zero delivery charge rather than leaving it out', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('order.totals.delivery.amount', '0.00'));
});

it('refuses the review to staff without the order permission, and to the order\'s own buyer', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);

    foreach ([testPlatformStaff(PlatformRole::InventoryManager), $this->karim->owner] as $user) {
        $this->actingAs($user)->get(route('admin.orders.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.orders.show', $order->public_id))->assertForbidden();
        $this->actingAs($user)
            ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'Trying to cancel from outside.'])
            ->assertForbidden();
    }

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending);
});

it('refuses order administration to staff who also trade on the platform', function () {
    // A business identity never holds platform order administration (§12 and
    // §18.4 read together), whatever role has been handed to it.
    $owner = $this->rahim->owner;
    $owner->assignRole(PlatformRole::OrderManager->value);
    $owner->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);

    $this->actingAs($owner->refresh())->get(route('admin.orders.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('admin.orders.show', $order->public_id))->assertForbidden();
});

it('lets a reviewer who may only read see an order but not cancel it', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);
    $reader = testPlatformStaff(PlatformRole::CourierManager);

    $this->actingAs($reader)
        ->get(route('admin.orders.show', $order->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.cancel', false));

    $this->actingAs($reader)
        ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'Buyer asked us to cancel it.'])
        ->assertForbidden();

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending);
});

it('lets an order manager cancel an unpaid order with a reason, kept for staff and audited', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);
    $manager = testPlatformStaff(PlatformRole::OrderManager);

    $this->actingAs($manager)
        ->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true));

    $this->actingAs($manager)
        ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'Buyer asked us to cancel by phone.'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order->refresh();
    $change = $order->statusHistory->last();

    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->payment?->status)->toBe(PaymentStatus::Cancelled)
        ->and($change?->source)->toBe(OrderStatusChangeSource::Staff)
        ->and($change?->changed_by)->toBe($manager->id)
        ->and($change?->internal_note)->toBe('Buyer asked us to cancel by phone.')
        ->and($change?->public_note)->toBe('orders.notes.cancelled_by_staff');

    $audit = DB::table('audit_logs')->where('action', 'order.cancelled_unpaid')->sole();

    expect($audit->actor_id)->toBe($manager->id)
        ->and($audit->auditable_id)->toBe($order->id)
        ->and($audit->reason)->toBe('Buyer asked us to cancel by phone.')
        ->and((bool) $audit->is_sensitive)->toBeTrue();

    // The buyer reads that Banij cancelled it, never the staff note.
    $page = $this->actingAs($this->karim->owner)->get(route('wholesale.orders.show', $order->public_id));

    $page->assertInertia(fn (Assert $page) => $page->where('order.status', 'cancelled'));
    expect(json_encode($page->viewData('page')))->not->toContain('Buyer asked us to cancel by phone.');
});

it('refuses a cancellation without a proper reason, and never cancels a paid order', function () {
    $order = Order::factory()->create(['business_account_id' => $this->karim->id]);
    $manager = testPlatformStaff(PlatformRole::OrderManager);

    $this->actingAs($manager)
        ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'short'])
        ->assertSessionHasErrors('reason');

    $order->payment?->transitionTo(PaymentStatus::Initiated)->save();
    $order->payment?->transitionTo(PaymentStatus::Paid)->save();

    $this->actingAs($manager)
        ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'Cancelling a paid order by mistake.'])
        ->assertSessionHasErrors(['reason' => __('orders.refused.not_awaiting_payment')]);

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
        ->and(DB::table('audit_logs')->where('action', 'order.cancelled_unpaid')->count())->toBe(0);
});

/**
 * A website order, as the intake creates one, for the staff screens to read.
 */
/**
 * @param  array<string, mixed>  $overrides
 */
function adminOrderWebsiteOrder(array $overrides = []): Order
{
    $account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
    $website = Website::factory()->forAccount($account)->active()->create(['name' => 'Ayesha Fashion']);

    $customer = WebsiteCustomer::create([
        'website_id' => $website->id,
        'mobile' => '+88017'.random_int(10000000, 99999999),
        'name' => 'Ayesha Rahman',
    ]);

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'business_account_id' => $account->id,
        'website_id' => $website->id,
        'website_customer_id' => $customer->id,
        'storefront_order_reference' => 'SF-2026-000481',
        'placed_by' => null,
        'cart_id' => null,
        'customer' => [
            'customer_id' => $customer->public_id,
            'name' => 'Ayesha Rahman',
            'mobile' => $customer->mobile,
            'email' => null,
            'is_guest' => true,
        ],
        ...$overrides,
    ]);
}

describe('website orders (§18.5, P5-23, P6-14)', function () {
    it('says which shop an order came through, and filters the list by source', function () {
        $website = adminOrderWebsiteOrder();
        $wholesale = Order::factory()->create(['business_account_id' => $this->karim->id]);

        $staff = testPlatformStaff(PlatformRole::OrderManager);

        $this->actingAs($staff)
            ->get(route('admin.orders.index', ['source' => OrderSource::Website->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.reference', $website->reference)
                ->where('orders.data.0.website', 'Ayesha Fashion')
                ->where('orders.data.0.storefront_reference', 'SF-2026-000481')
                ->has('sources'));

        $this->actingAs($staff)
            ->get(route('admin.orders.index', ['source' => OrderSource::ErpWholesale->value]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.reference', $wholesale->reference));

        // And found by the shop's name or the storefront's own reference.
        $this->actingAs($staff)
            ->get(route('admin.orders.index', ['search' => 'SF-2026-000481']))
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1));

        $this->actingAs($staff)
            ->get(route('admin.orders.index', ['search' => 'Ayesha Fashion']))
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1));
    });

    it('shows a COD order\'s payment as pending on its details page until delivery, then paid, never draft', function () {
        $cod = adminOrderWebsiteOrder();
        $wholesale = Order::factory()->create(['business_account_id' => $this->karim->id]);
        $staff = testPlatformStaff(PlatformRole::OrderManager);

        // The list carries no payment line at all.
        $this->actingAs($staff)->get(route('admin.orders.index'))
            ->assertInertia(fn (Assert $page) => $page->missing('orders.data.0.payment_status'));

        $this->actingAs($staff)->get(route('admin.orders.show', $cod->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', 'cod_pending'));

        // A wholesale order really is waiting on its gateway payment.
        $this->actingAs($staff)->get(route('admin.orders.show', $wholesale->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', PaymentStatus::Draft->value));

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $cod->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $this->actingAs($staff)->get(route('admin.orders.show', $cod->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', PaymentStatus::Paid->value));
    });

    it('shows the shop, the storefront reference and the customer to look up', function () {
        $order = adminOrderWebsiteOrder();

        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/orders/show')
                ->where('order.website.name', 'Ayesha Fashion')
                ->where('order.storefront_reference', 'SF-2026-000481')
                ->where('order.website_customer.is_guest', true)
                ->where('order.customer.name', 'Ayesha Rahman'));
    });

    it('shows a cash-on-delivery confirmation with its failed attempts, and never the code', function () {
        // Placed as a cash-on-delivery order is: waiting for its customer,
        // with a payment that names no gateway because none is used (§28).
        $order = adminOrderWebsiteOrder(['status' => OrderStatus::CustomerVerificationPending]);
        $order->payment?->forceFill(['expires_at' => now()->addDay()])->save();

        $codes = app(VerificationCodes::class);
        $code = $codes->issue(SendCodConfirmationCode::PURPOSE, $order->public_id);

        // One wrong guess, so the count staff read is a real one.
        $codes->verify(SendCodConfirmationCode::PURPOSE, $order->public_id, '000000');

        $response = $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->get(route('admin.orders.show', $order->public_id));

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.payment.method', 'cod')
                ->where('order.confirmation.state', 'pending')
                ->where('order.confirmation.code_outstanding', true)
                ->where('order.confirmation.attempts_used', 1)
                ->where('order.confirmation.attempts_allowed', VerificationCodes::MAX_ATTEMPTS)
                // Issued here directly, so no text was tried.
                ->where('order.confirmation.code_delivery', null)
                ->where('order.confirmation.sends_allowed', SendCodConfirmationCode::MAX_SENDS)
                // Nobody has paid, so staff may still cancel it, with a reason.
                ->where('can.cancel', true));

        expect((string) json_encode($response->viewData('page')['props']['order']))->not->toContain($code);
    });

    it('refuses the website order to the partner who owns the shop, and to staff without the permission', function () {
        $order = adminOrderWebsiteOrder();
        $owner = $order->businessAccount->owner;

        // Owning the shop is not staff access, whatever roles exist (§31.3).
        $this->actingAs($owner)->get(route('admin.orders.show', $order->public_id))->assertForbidden();
        $this->actingAs($owner)->get(route('admin.orders.index'))->assertForbidden();

        $this->actingAs(testPlatformStaff(PlatformRole::KycManager))
            ->get(route('admin.orders.show', $order->public_id))
            ->assertForbidden();
    });
});
