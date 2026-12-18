<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Insights;
use App\Domain\Reporting\Queries\PartnerOverview;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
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

function partnerDashboardOrder(int $accountId, string $subtotal, OrderSource $source = OrderSource::Website): Order
{
    $factory = $source === OrderSource::Website ? Order::factory()->fromStorefront() : Order::factory();

    $order = $factory->create([
        'business_account_id' => $accountId,
        'subtotal' => Money::fromDecimal($subtotal),
        'total' => Money::fromDecimal($subtotal),
        'placed_at' => CarbonImmutable::parse('2026-12-14 10:00'),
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
                ->where('performance.measures.0.key', 'sales')
                ->where('performance.measures.0.metric.value.amount', '1200.00')
                ->where('performance.measures.3.key', 'orders')
                ->where('performance.measures.3.metric.value', 1)
                ->where('stages.total', 1)
                // The area-by-area panels are off the partner dashboard (decided 2026-12-15).
                ->missing('panels')
                ->has('lists.recent_orders', 1)));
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
                ->has('performance.measures', 1)
                ->where('performance.measures.0.key', 'profit')
                ->missing('today.sales')
                ->missing('today.orders')
                ->has('today.profit_on_its_way')
                ->has('profit.credited')
                ->where('profit.purchases', null)
                ->where('stages', [])
                ->missing('panels')
                ->where('lists', [])));
});

/**
 * A delivered Storefront order's settlement, as the books hold it.
 *
 * @param  array<string, mixed>  $overrides
 */
function partnerDashboardProfit(Order $order, string $goods, string $cost, string $profit, array $overrides = []): void
{
    DB::table('partner_storefront_profits')->insert([
        'public_id' => (string) str()->ulid(),
        'order_id' => $order->id,
        'business_account_id' => $order->business_account_id,
        'currency_code' => 'BDT',
        'status' => 'holding',
        'delivered_at' => CarbonImmutable::parse('2026-12-14 18:00'),
        'collected_at' => CarbonImmutable::parse('2026-12-14 18:00'),
        'release_at' => CarbonImmutable::parse('2026-12-15 18:00'),
        'selling_amount' => $goods,
        'cost_amount' => $cost,
        'profit_amount' => $profit,
        'breakdown' => json_encode(['net_product_selling' => $goods, 'prepaid_cost' => '0.00']),
        'formula_version' => 4,
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

function partnerDashboardFilters(object $account): DashboardFilters
{
    return DashboardFilters::forAccount(Request::create('/dashboard', 'GET', ['period' => 'last_7_days']), $account);
}

it('never counts what the business bought wholesale as something it sold', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    partnerDashboardOrder($this->account->id, '257500.00', OrderSource::ErpWholesale);

    $overview = app(PartnerOverview::class);
    $filters = partnerDashboardFilters($this->account);
    $measures = collect($overview->performance($filters, true)['measures'])->keyBy('key');

    expect($measures['sales']['metric']['value']['amount'])->toBe('1200.00')
        ->and($measures['orders']['metric']['value'])->toBe(1)
        ->and($overview->kpis($filters, true)['sales_placed']['value']['amount'])->toBe('1200.00')
        ->and($overview->stages($filters)['total'])->toBe(1)
        // Told apart, not lost.
        ->and($overview->profit($filters, true)['purchases']['value']['amount'])->toBe('257500.00')
        ->and($overview->lists($filters, true)['recent_orders'])->toHaveCount(2);
});

it('shows profit as what the delivered orders stand at, and the lines add up to it', function () {
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '1000.00'), '1000.00', '600.00', '380.00');
    // Credited, then part of it taken back by a return: what stayed is what counts.
    $credit = app(WalletService::class)->credit(
        app(OpenWallet::class)->handle($this->account),
        LedgerTransactionType::TopUpCredit,
        Money::fromDecimal('190.00'),
        new PostingContext(source: 'manual', description: 'Profit'),
    );
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '500.00'), '500.00', '300.00', '190.00', [
        'status' => 'released', 'released_at' => CarbonImmutable::parse('2026-12-15 02:00'), 'wallet_transaction_id' => $credit->id,
        'released_amount' => '190.00', 'reversed_amount' => '40.00',
    ]);

    $profit = app(PartnerOverview::class)->profit(partnerDashboardFilters($this->account), true);

    expect($profit['orders'])->toBe(2)
        ->and($profit['sales']['value']['amount'])->toBe('1500.00')
        ->and($profit['cost']['value']['amount'])->toBe('900.00')
        ->and($profit['profit']['value']['amount'])->toBe('530.00')
        ->and($profit['fees']['value']['amount'])->toBe('70.00')
        ->and($profit['profit']['share'])->toBe('35.3');
});

it('leaves out profit nobody can be sure of yet', function (array $settlement) {
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '1000.00'), '1000.00', '600.00', '380.00', $settlement);

    $profit = app(PartnerOverview::class)->profit(partnerDashboardFilters($this->account), true);

    expect($profit['orders'])->toBe(0)
        ->and($profit['profit']['value']['amount'])->toBe('0.00');
})->with([
    'not delivered' => [['status' => 'awaiting_facts', 'delivered_at' => null, 'release_at' => null]],
    'cancelled' => [['status' => 'cancelled']],
    'waiting for a person' => [['status' => 'review_required']],
    'partly delivered and not counted (D74)' => [['status' => 'blocked', 'status_reason' => 'kept_not_recorded']],
]);

it('says what is in the 24-hour hold and when the next of it is credited', function () {
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '1000.00'), '1000.00', '600.00', '380.00');
    // A loss waiting out the same hold is charged, not paid (D72).
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '500.00'), '500.00', '600.00', '-120.00');
    partnerDashboardProfit(partnerDashboardOrder(testBusinessAccount()->id, '900.00'), '900.00', '100.00', '790.00');

    expect(app(PartnerOverview::class)->today(partnerDashboardFilters($this->account), true)['profit_on_its_way'])
        ->toMatchArray(['formatted' => '৳380.00', 'orders' => 1, 'next_at' => CarbonImmutable::parse('2026-12-15 18:00')->toIso8601String()]);
});

it('calls a loss a loss', function () {
    partnerDashboardProfit(partnerDashboardOrder($this->account->id, '500.00'), '500.00', '600.00', '-120.00');

    $profit = app(PartnerOverview::class)->profit(partnerDashboardFilters($this->account), true);
    $insight = (new Insights)->margin($profit)->toArray()[0];

    expect($profit['profit']['share'])->toBe('-24.0')
        ->and($insight['key'])->toBe('margin_loss')
        ->and($insight['body'])->toStartWith('৳120.00 below');
});
