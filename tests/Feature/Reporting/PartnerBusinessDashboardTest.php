<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A partner's own business overview on their dashboard: the admin dashboard's
 * figures, only ever for this business, whatever the address asks for, and
 * only what this member may open elsewhere.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $this->account = testBusinessAccount();
    $this->owner = $this->account->owner;
});

/** An order a customer placed on one of the business's websites. */
function partnerDashboardOrder(int $accountId, string $subtotal, string $placedAt = '2026-12-14 10:00'): Order
{
    $order = Order::factory()->fromStorefront()->create([
        'business_account_id' => $accountId,
        'subtotal' => Money::fromDecimal($subtotal),
        'total' => Money::fromDecimal($subtotal),
        'placed_at' => CarbonImmutable::parse($placedAt),
    ]);
    DB::table('orders')->where('id', $order->id)->update(['stage' => 'pending']);

    return $order;
}

it('shows the owner their own business only, even when the address names another', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    $other = testBusinessAccount();
    partnerDashboardOrder($other->id, '9000.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard', ['partner' => $other->public_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.partner.value', $this->account->public_id)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis.sales_placed.value.amount', '1200.00')
                ->where('kpis.orders.value', 1)
                ->where('charts.stages.total', 1)
                // The area-by-area panels are off the partner dashboard (decided 2026-12-15).
                ->missing('panels')
                ->has('lists.recent_orders', 1)));
});

it('counts what customers bought as sales, never the partner\'s own wholesale purchases', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    // Bought from Banij, not sold (D79).
    $purchase = Order::factory()->create([
        'business_account_id' => $this->account->id,
        'subtotal' => Money::fromDecimal('50000.00'),
        'total' => Money::fromDecimal('50000.00'),
        'placed_at' => CarbonImmutable::parse('2026-12-14 11:00'),
    ]);
    expect($purchase->source->value)->toBe('erp_wholesale');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $loaded) => $loaded
            ->where('kpis.sales_placed.value.amount', '1200.00')
            ->where('kpis.orders.value', 1)
            ->where('charts.stages.total', 1)
            // Still one of their orders, so it is listed as one.
            ->has('lists.recent_orders', 2)));
});

it('shows what was delivered, an order\'s average, what awaits payment, what an order earns and what was paid out', function () {
    // It is 12:00 on 15 December; the helper's own order is yesterday at 10:00.
    partnerDashboardOrder($this->account->id, '500.00');
    partnerDashboardOrder($this->account->id, '800.00', '2026-12-15 09:00');
    // Their own purchase is not a sale (D79), nor is another business's order.
    Order::factory()->create([
        'business_account_id' => $this->account->id,
        'subtotal' => Money::fromDecimal('50000.00'),
        'total' => Money::fromDecimal('50000.00'),
        'placed_at' => CarbonImmutable::parse('2026-12-15 10:00'),
    ]);
    $stranger = partnerDashboardOrder(testBusinessAccount()->id, '9000.00', '2026-12-15 09:00');

    // Profit credited on two of their orders, ৳300 and ৳100; a stranger's is not theirs.
    $credit = function (Order $order, string $amount): void {
        // A released profit is always the wallet credit that paid it.
        $credited = app(WalletService::class)->credit(
            app(OpenWallet::class)->handle(BusinessAccount::query()->findOrFail($order->business_account_id)),
            LedgerTransactionType::SalesCredit,
            Money::fromDecimal($amount, Currency::BDT),
            new PostingContext(source: 'storefront_profit', description: 'Fixture'),
        );

        DB::table('partner_storefront_profits')->insert([
            'public_id' => (string) str()->ulid(),
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'currency_code' => 'BDT',
            'status' => 'released',
            'released_amount' => $amount,
            'released_at' => CarbonImmutable::parse('2026-12-15 08:00'),
            'wallet_transaction_id' => $credited->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };
    $credit(partnerDashboardOrder($this->account->id, '1000.00', '2026-12-10 09:00'), '300.00');
    $credit(partnerDashboardOrder($this->account->id, '1000.00', '2026-12-11 09:00'), '100.00');
    $credit($stranger, '5000.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            // Each figure once: no row of today's figures beside the period's.
            ->missing('today')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->missing('today')
                // All time: four orders, ৳825 on average.
                ->where('kpis.orders.value', 4)
                ->where('kpis.average_order.value.amount', '825.00')
                ->has('kpis.sales_delivered')
                ->where('kpis.profit_holding.value.amount', '0.00')
                ->where('kpis.profit_released.value.amount', '400.00')
                ->where('kpis.profit_per_order.value.amount', '200.00')
                ->missing('kpis.customers')
                ->where('kpis.withdrawals_paid.value.amount', '0.00')
                ->missing('kpis.live_websites')));
});

it('shows ৳0.00, never "not available", for an average with nothing behind it', function () {
    // Yesterday's order; today has none and no profit was credited.
    partnerDashboardOrder($this->account->id, '500.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard', ['period' => 'today']))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $loaded) => $loaded
            ->where('kpis.average_order.available', true)
            ->where('kpis.average_order.value.amount', '0.00')
            ->where('kpis.profit_per_order.available', true)
            ->where('kpis.profit_per_order.value.amount', '0.00')));
});

it('links recent orders to the partner\'s own screens, never the admin\'s', function () {
    partnerDashboardOrder($this->account->id, '500.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $loaded) => $loaded
            ->where('lists.recent_orders.0.href', fn (string $href) => ! str_contains($href, '/admin/'))));
});

it('ignores a website that is not this business\'s', function () {
    $theirs = Website::factory()->forAccount(testBusinessAccount())->create();
    $mine = Website::factory()->forAccount($this->account)->create();

    $this->actingAs($this->owner)
        ->get(route('dashboard', ['website' => $theirs->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.website', null)
            ->where('websiteOptions', [['value' => $mine->public_id, 'label' => $mine->name]]));
});

it('keeps sales away from a member who may not see orders, and shows them the wallet', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

    $this->actingAs($staff)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('websiteOptions', [])
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->missing('kpis.sales_placed')
                ->missing('kpis.orders')
                ->missing('kpis.average_order')
                ->missing('kpis.customers')
                ->has('kpis.profit_released')
                ->has('kpis.profit_holding')
                ->where('charts', [])
                ->missing('panels')
                ->where('lists', [])));
});
