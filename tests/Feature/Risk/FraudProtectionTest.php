<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\PlaceOrderOnBehalf;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\Actions\ConfigureFraudProtection;
use App\Domain\Risk\Actions\ForgetOldRiskData;
use App\Domain\Risk\Actions\ManageRiskLists;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Risk\Data\ClientSignals;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\Enums\RiskLevel;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\Models\RiskListEntry;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Integrations\Courier\Steadfast\SteadfastCredentials;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Fraud protection and customer order history (D47), through the same storefront
 * API a shop uses and the same screens staff and Partners open.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    // Pages are rendered by the browser here, not by a developer's own Vite.
    config(['inertia.ssr.enabled' => false]);

    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->account = websiteTestAccount();
    // A Conditional account takes cash on delivery only with wallet cover.
    websiteTestWallet($this->account, '100000.00');
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::OrdersWrite, CredentialScope::OrdersRead]);
    $this->selection = fraudTestSelection($this->website);
    websiteTestOwnsSelection($this->selection, 100);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

function fraudTestSelection(Website $website): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('1000.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

/**
 * Switch protection on, with any of its figures changed.
 *
 * @param  array<string, mixed>  $values
 * @param  array<string, array<string, mixed>>  $rules
 */
function fraudTestOn(array $values = [], array $rules = []): void
{
    $filled = [];

    foreach ($rules as $code => $figures) {
        $filled[$code] = ['enabled' => true, ...$figures];
    }

    app(ConfigureFraudProtection::class)->handle(test()->staff, ['enabled' => true, ...$values], $filled);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fraudTestSubmit(array $overrides = [], ?array $credential = null, ?WebsiteProduct $selection = null, int $quantity = 1, ?string $key = null): TestResponse
{
    $money = fn (string $amount) => ['amount' => $amount, 'currency' => 'BDT'];
    $goods = number_format(1000 * $quantity, 2, '.', '');
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, 'orders', method: 'POST', body: (string) json_encode(array_replace_recursive([
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'customer' => ['name' => 'Ayesha Rahman', 'phone' => '01712345678', 'is_guest' => true],
        'shipping_address' => ['line1' => 'House 12, Road 5, Block C', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD', 'area_id' => deliveryTestAreaId()],
        'items' => [['sku' => ($selection ?? test()->selection)->product->sku, 'quantity' => $quantity, 'unit_price' => $money('1000.00')]],
        'totals' => [
            'subtotal' => $money($goods), 'discount' => $money('0.00'), 'shipping' => $money('60.00'),
            'tax' => $money('0.00'), 'grand_total' => $money(number_format(1000 * $quantity + 60, 2, '.', '')),
        ],
        'payment' => ['method' => 'cod'],
    ], $overrides)), overrides: ['headers' => ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Content-Type' => 'application/json']]);
}

function fraudTestOrder(array $overrides = [], ?array $credential = null, ?WebsiteProduct $selection = null, int $quantity = 1): Order
{
    $response = fraudTestSubmit($overrides, $credential, $selection, $quantity)->assertCreated();

    return Order::query()->where('public_id', $response->json('id'))->firstOrFail();
}

/** Put an order where its story would have ended, without walking it there. */
function fraudTestEnded(Order $order, OrderStatus $status, ?OrderDeliveryStatus $delivery = null): void
{
    fraudTestPut($order, array_filter([
        'status' => $status->value,
        'delivery_status' => $delivery?->value,
        'cancelled_at' => $status === OrderStatus::Cancelled ? now() : null,
        'placed_at' => now()->subDays(3),
    ]));
}

/**
 * Past the database's own rules about which step follows which.
 *
 * @param  array<string, mixed>  $columns
 */
function fraudTestPut(Order $order, array $columns): void
{
    if (($columns['status'] ?? null) === OrderStatus::OnHold->value) {
        $columns += ['held_at' => now(), 'hold_reason' => 'Test'];
    }

    DB::statement('ALTER TABLE orders DISABLE TRIGGER USER');
    DB::table('orders')->where('id', $order->id)->update($columns);
    DB::statement('ALTER TABLE orders ENABLE TRIGGER USER');

    // Written past the model, so the stage it shows (D50) is worked out again here.
    Order::query()->findOrFail($order->id)->refreshStage();
}

/** Another Partner's shop, with its own product and API key. */
function fraudTestOtherShop(): array
{
    $account = websiteTestAccount();
    websiteTestWallet($account, '100000.00');
    $website = Website::factory()->forAccount($account)->active()->create();
    $selection = fraudTestSelection($website);
    websiteTestOwnsSelection($selection, 100);

    return [$account, $website, $selection, storefrontCredential($website, [CredentialScope::OrdersWrite, CredentialScope::OrdersRead])];
}

function fraudTestCourier(string $provider, array $secrets = []): void
{
    $settings = app(SettingsRepository::class);
    $settings->define(CourierHistorySettings::key($provider, 'enabled'), 'fraud', SettingType::Boolean, true);

    // Keys are the ones parcels are booked with (Settings → Couriers).
    foreach ($secrets as $field => $value) {
        $settings->define(CourierAccounts::key($provider, $field), 'courier', SettingType::String, $value, isEncrypted: true);
    }
}

function fraudTestSteadfastKeys(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define(SteadfastCredentials::API_KEY, 'courier', SettingType::String, 'steadfast-key', isEncrypted: true);
    $settings->define(SteadfastCredentials::SECRET_KEY, 'courier', SettingType::String, 'steadfast-secret', isEncrypted: true);
}

describe('switched off', function () {
    it('changes nothing about an order and keeps nothing about the visitor', function () {
        $client = ['client' => ['ip' => '103.4.145.20', 'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130', 'device_id' => str_repeat('a', 32)]];

        fraudTestSubmit($client)->assertCreated()->assertJsonPath('status', 'confirmed');
        fraudTestSubmit($client)->assertCreated()->assertJsonPath('status', 'confirmed');

        expect(OrderRiskAssessment::query()->count())->toBe(0);
    });

    it('still shows customer history', function () {
        $order = fraudTestOrder();

        $this->actingAs($this->staff)->getJson(route('admin.orders.customer-history.show', $order->public_id))
            ->assertOk()
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.incomplete', 1)
            ->assertJsonPath('risk', null);
    });
});

describe('refusing an order', function () {
    it('refuses the same order twice, but not the same request sent again', function () {
        fraudTestOn();
        $key = (string) Str::uuid();
        $body = ['storefront_order_reference' => 'SF-SAME'];

        fraudTestSubmit($body, key: $key)->assertCreated();
        // The shop's own retry gets its order back.
        fraudTestSubmit($body, key: $key)->assertSuccessful()->assertJsonPath('storefront_order_reference', 'SF-SAME');

        $refused = fraudTestSubmit()->assertStatus(409)->assertJsonPath('error.code', 'repeated_order');
        // Whoever asks is not told of the order the number already has.
        expect($refused->getContent())->not->toContain('SF-SAME');

        // Something else, another customer, or later on: taken.
        fraudTestSubmit(quantity: 2)->assertCreated();
        fraudTestSubmit(['customer' => ['phone' => '01812345678']])->assertCreated();
        $this->travel(11)->minutes();
        fraudTestSubmit()->assertCreated();
    });

    it('takes the order again after the first one was cancelled', function () {
        fraudTestOn();
        $order = fraudTestOrder();
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Changed their mind');

        fraudTestSubmit()->assertCreated();
    });

    it('limits orders from one number, one device and one address', function (array $rule, array $first, array $next) {
        fraudTestOn(rules: ['duplicate_order' => ['enabled' => false], ...$rule]);

        fraudTestSubmit($first)->assertCreated();
        fraudTestSubmit($first, quantity: 2)->assertCreated();
        fraudTestSubmit($next, quantity: 3)->assertStatus(422)->assertJsonPath('error.code', 'too_many_orders');

        // Once the time is up it may order again.
        $this->travel(2)->hours();
        fraudTestSubmit($next, quantity: 3)->assertCreated();
    })->with([
        'number' => [['mobile_rate' => ['limit' => 2, 'window' => 1]], [], []],
        'device' => [
            ['device_rate' => ['limit' => 2, 'window' => 1]],
            ['client' => ['device_id' => str_repeat('d', 32)]],
            ['client' => ['device_id' => str_repeat('d', 32)], 'customer' => ['phone' => '01912345678']],
        ],
        'address' => [
            ['ip_rate' => ['limit' => 2, 'window' => 1]],
            ['client' => ['ip' => '103.4.145.20']],
            ['client' => ['ip' => '103.4.145.20'], 'customer' => ['phone' => '01912345678']],
        ],
    ]);

    it('refuses a blocked number in every shop, and takes a trusted one whatever the limits', function () {
        fraudTestOn(rules: ['mobile_rate' => ['limit' => 1, 'window' => 24]]);
        [, , $selection, $credential] = fraudTestOtherShop();
        $lists = app(ManageRiskLists::class);

        $lists->add(RiskListKind::Mobile, RiskListEffect::Block, '01712-345678', $this->staff);
        fraudTestSubmit()->assertStatus(422)->assertJsonPath('error.code', 'order_not_accepted');
        fraudTestSubmit(credential: $credential, selection: $selection)->assertStatus(422);

        $lists->add(RiskListKind::Mobile, RiskListEffect::Allow, '+8801712345678', $this->staff);
        expect(RiskListEntry::query()->count())->toBe(1);
        fraudTestSubmit()->assertCreated();
        fraudTestSubmit()->assertCreated();
    });

    it('keeps a partner\'s own block to that partner\'s shops', function () {
        fraudTestOn();
        [, , $selection, $credential] = fraudTestOtherShop();
        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Block, '01712345678', $this->account->owner, $this->account);

        fraudTestSubmit()->assertStatus(422);
        fraudTestSubmit(credential: $credential, selection: $selection)->assertCreated();
    });

    it('forgets a block that has ended', function () {
        fraudTestOn();
        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Block, '01712345678', $this->staff, expiresAt: now()->addDay()->toImmutable());

        fraudTestSubmit()->assertStatus(422);
        $this->travel(2)->days();
        fraudTestSubmit()->assertCreated();
    });

    it('blocks an address or device, but not a trusted customer using it', function () {
        fraudTestOn();
        $ip = ['client' => ['ip' => '103.4.145.20']];
        app(ManageRiskLists::class)->add(RiskListKind::Ip, RiskListEffect::Block, '103.4.145.20', $this->staff);

        fraudTestSubmit($ip)->assertStatus(422);
        fraudTestSubmit(['client' => ['ip' => '103.4.145.21']])->assertCreated();

        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Allow, '01812345678', $this->staff);
        fraudTestSubmit([...$ip, 'customer' => ['phone' => '01812345678']])->assertCreated();
    });

    it('takes and holds a blocked customer\'s order where staff chose that', function () {
        fraudTestOn(['blocked_action' => 'hold', 'hold' => false]);
        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Block, '01712345678', $this->staff);

        $order = fraudTestOrder();

        expect($order->status)->toBe(OrderStatus::OnHold)
            ->and($order->riskAssessment->score)->toBe(100)
            ->and($order->riskAssessment->hold_state)->toBe(RiskHoldState::Held);
    });

    it('does nothing with a rule that is off', function () {
        fraudTestOn(rules: ['duplicate_order' => ['enabled' => false]]);

        fraudTestSubmit()->assertCreated();
        fraudTestSubmit()->assertCreated();
    });
});

describe('scoring an order', function () {
    it('gives an ordinary order a low score', function () {
        fraudTestOn();
        $order = fraudTestOrder();

        expect($order->status)->toBe(OrderStatus::Confirmed)
            ->and($order->riskAssessment->level)->toBe(RiskLevel::Low)
            ->and($order->riskAssessment->hold_state)->toBe(RiskHoldState::None);
    });

    it('adds points for what looks wrong and takes them off for a good record', function () {
        fraudTestOn(['hold' => false], ['high_quantity' => ['limit' => 5, 'points' => 10], 'duplicate_order' => ['enabled' => false]]);

        $order = fraudTestOrder(['customer' => ['name' => 'test'], 'shipping_address' => ['line1' => 'abc']], quantity: 6);
        $rules = array_column($order->riskAssessment->signals, 'points', 'rule');

        expect($rules)->toHaveKeys(['fake_name', 'short_address', 'high_quantity', 'high_value', 'not_verified'])
            ->and($order->riskAssessment->score)->toBe(array_sum($rules));

        // Two delivered orders count in the customer's favour.
        fraudTestEnded($order, OrderStatus::Delivered, OrderDeliveryStatus::Delivered);
        fraudTestEnded(fraudTestOrder(), OrderStatus::Delivered, OrderDeliveryStatus::Delivered);
        $again = fraudTestOrder();

        expect(array_column($again->riskAssessment->signals, 'rule'))->toContain('past_delivered')
            ->and($again->riskAssessment->score)->toBe(0);
    });

    it('counts returned parcels from every shop on Banij', function () {
        fraudTestOn(['hold' => false], ['failed_deliveries' => ['limit' => 2, 'points' => 40]]);
        [, , $selection, $credential] = fraudTestOtherShop();

        foreach ([1, 2] as $quantity) {
            fraudTestEnded(fraudTestOrder([], $credential, $selection, $quantity), OrderStatus::DeliveryFailed, OrderDeliveryStatus::FailedDelivery);
        }

        $signal = collect(fraudTestOrder()->riskAssessment->signals)->firstWhere('rule', 'failed_deliveries');

        expect($signal)->toMatchArray(['points' => 40, 'detail' => ['count' => 2, 'limit' => 2]]);
    });

    it('sees one device or address used with many numbers', function () {
        fraudTestOn(['hold' => false], ['shared_device' => ['limit' => 2, 'window' => 24, 'points' => 25], 'shared_ip' => ['limit' => 2, 'window' => 24, 'points' => 10]]);
        $client = ['client' => ['ip' => '2400:c600:1234:5678::1', 'device_id' => str_repeat('k', 24), 'user_agent' => 'Mozilla/5.0 (iPhone) Safari/605']];

        fraudTestOrder($client);
        // The same household on IPv6: only the last part of the address changed.
        $order = fraudTestOrder(array_replace_recursive($client, ['customer' => ['phone' => '01812345678'], 'client' => ['ip' => '2400:c600:1234:5678::ffff']]));

        expect(array_column($order->riskAssessment->signals, 'rule'))->toContain('shared_device', 'shared_ip')
            ->and($order->riskAssessment->browser)->toBe('Safari on iPhone')
            ->and($order->riskAssessment->ip_masked)->not->toContain('ffff');
    });

    it('never keeps a number, address or device it could be read back from', function () {
        fraudTestOn();
        fraudTestOrder(['client' => ['ip' => '103.4.145.20', 'device_id' => 'device-0123456789abcdef']]);

        $row = json_encode(DB::table('order_risk_assessments')->sole());
        expect($row)->not->toContain('103.4.145.20')->not->toContain('1712345678')->not->toContain('device-0123456789abcdef');

        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Block, '01712345678', $this->staff);
        expect(json_encode(DB::table('risk_list_entries')->sole()))->not->toContain('1712345678');
        expect(json_encode(AuditLog::query()->where('action', 'fraud_protection.list_added')->sole()))->not->toContain('1712345678');
    });

    it('drops what a visitor\'s browser could not really have said', function () {
        expect(ClientSignals::from(['ip' => '192.168.1.5', 'device_id' => 'x', 'user_agent' => '']))
            ->toEqual(new ClientSignals)
            ->and(ClientSignals::from('nonsense'))->toEqual(new ClientSignals);

        fraudTestOn();
        fraudTestSubmit(['client' => ['ip' => 'not-an-ip', 'device_id' => '<script>']])->assertCreated();
    });

    it('knows a made-up name from a real one', function (string $name, bool $fake) {
        expect(AssessOrderRisk::looksMadeUp($name))->toBe($fake);
    })->with([['test', true], ['aaaa', true], ['1234', true], ['', true], ['Ayesha', false], ['আয়েশা', false], ['Li', false], ['মো', false]]);
});

describe('holding a risky order', function () {
    beforeEach(function () {
        fraudTestOn(['high_at' => 50, 'medium_at' => 20], ['fake_name' => ['points' => 60]]);
        $this->risky = ['customer' => ['name' => 'test']];
    });

    it('holds it with its stock kept, and confirms it when somebody approves', function () {
        $response = fraudTestSubmit($this->risky)->assertCreated()->assertJsonPath('status', 'on_hold');
        $order = Order::query()->where('public_id', $response->json('id'))->firstOrFail();
        $reservation = $order->items()->sole()->stockReservation;

        expect($reservation->status)->toBe(StockReservationStatus::Active)
            ->and($reservation->expires_at->isAfter(now()->addDays(300)))->toBeTrue()
            ->and($order->riskAssessment->resume_status)->toBe(OrderStatus::Confirmed);

        $this->actingAs($this->staff)->postJson(route('admin.orders.customer-history.release', $order->public_id), ['note' => 'Called them'])
            ->assertOk()
            ->assertJsonPath('hold.state', 'released')
            ->assertJsonPath('urls.release', null);

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($order->held_at)->toBeNull()
            ->and($order->statusHistory()->reorder('id', 'desc')->first()->public_note)->toBe('orders.notes.review_passed')
            ->and(AuditLog::query()->where('action', 'order.risk_released')->exists())->toBeTrue();

        // Decided once.
        $this->postJson(route('admin.orders.customer-history.release', $order->public_id))->assertUnprocessable();
    });

    it('cancels it and gives the stock back when somebody rejects it', function () {
        $order = fraudTestOrder($this->risky);

        $this->actingAs($this->staff)->postJson(route('admin.orders.customer-history.reject', $order->public_id), ['note' => ''])->assertUnprocessable();
        $this->postJson(route('admin.orders.customer-history.reject', $order->public_id), ['note' => 'Number is not theirs'])->assertOk();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->items()->sole()->stockReservation->status)->toBe(StockReservationStatus::Released)
            ->and($order->riskAssessment->refresh()->hold_state)->toBe(RiskHoldState::Rejected);
    });

    it('lets the customer cancel it from the shop while it waits', function () {
        $order = fraudTestOrder($this->risky);

        storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id.'/cancellation', method: 'POST', overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        expect($order->riskAssessment->refresh()->hold_state)->toBe(RiskHoldState::Rejected);
    });

    // Staff end any hold by cancelling too, since 2026-12-16; only its own review is recorded here.
    it('records no review when staff cancel an order held for another reason', function () {
        $order = fraudTestOrder();
        app(HoldOrder::class)->handle($order, $this->staff, 'The customer asked us to wait.');

        app(CancelStoreOrder::class)->handle($order->refresh(), $this->staff, 'The customer changed their mind.');

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->riskAssessment?->hold_state)->not->toBe(RiskHoldState::Rejected)
            ->and($order->riskAssessment?->reviewed_by)->toBeNull();
    });

    it('holds nothing while holding is off, and never a trusted customer', function () {
        fraudTestOn(['hold' => false]);
        expect(fraudTestOrder($this->risky)->status)->toBe(OrderStatus::Confirmed);

        fraudTestOn(['hold' => true]);
        app(ManageRiskLists::class)->add(RiskListKind::Mobile, RiskListEffect::Allow, '01812345678', $this->staff);
        $trusted = fraudTestOrder(['customer' => ['name' => 'test', 'phone' => '01812345678']]);
        expect($trusted->status)->toBe(OrderStatus::Confirmed)->and($trusted->riskAssessment->score)->toBe(0);
    });

    it('waits for the customer\'s code first, and answers a repeated confirmation the same way', function () {
        $this->website->forceFill(['sms_verification_enabled' => true])->save();
        fraudTestOn([], ['code_verified' => ['points' => 5]]);
        $order = fraudTestOrder($this->risky);
        expect($order->status)->toBe(OrderStatus::CustomerVerificationPending);

        $codes = Mockery::mock(app(VerificationCodes::class))->makePartial();
        $codes->shouldReceive('verify')->andReturn(true);
        app()->instance(VerificationCodes::class, $codes);

        app(ConfirmCodOrder::class)->handle($order, '123456');
        app(ConfirmCodOrder::class)->handle($order, '123456');

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($order->statusHistory()->where('new_status', OrderStatus::OnHold->value)->count())->toBe(1);

        $this->actingAs($this->staff)->getJson(route('admin.orders.customer-history.show', $order->public_id))
            ->assertJsonPath('verification.status', 'verified')
            ->assertJsonPath('verification.times', 1)
            ->assertJsonPath('hold.state', 'held');
    });

    it('lets staff hold a confirmed order and let it go on again', function () {
        $order = fraudTestOrder();

        $this->actingAs($this->staff)->postJson(route('admin.orders.customer-history.hold', $order->public_id), ['note' => 'Looks odd'])->assertOk();
        expect($order->refresh()->status)->toBe(OrderStatus::OnHold);

        $this->postJson(route('admin.orders.customer-history.release', $order->public_id))->assertOk();
        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);

        // One already being worked on is not held.
        fraudTestPut($order, ['status' => OrderStatus::Packing->value]);
        $this->postJson(route('admin.orders.customer-history.hold', $order->public_id), ['note' => 'Late'])->assertUnprocessable();
    });

    it('does not stop a partner taking an order by hand for being the same again', function () {
        $first = fraudTestOrder();
        $this->actingAs($this->account->owner);
        $place = fn (string $key) => app(PlaceOrderOnBehalf::class)->handle(
            $this->website->refresh(), $this->account->owner, ['name' => 'Ayesha Rahman', 'mobile' => '01712345678'],
            ['line1' => 'House 12, Road 5, Block C', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD'],
            [['sku' => $this->selection->product->sku, 'quantity' => 1]], $key,
            deliveryLocation: app(DeliveryAreas::class)->find(deliveryTestAreaId()),
        );

        [$order, $placed] = $place('by-hand-1');

        expect($placed)->toBeTrue()
            ->and($order->riskAssessment->is_manual)->toBeTrue()
            ->and(array_column($order->riskAssessment->signals, 'rule'))->toContain('duplicate_order');
    });
});

describe('customer history', function () {
    beforeEach(function () {
        fraudTestOn(['hold' => false], ['duplicate_order' => ['enabled' => false], 'mobile_rate' => ['enabled' => false]]);
        [$this->otherAccount, , $this->otherSelection, $this->otherCredential] = fraudTestOtherShop();

        fraudTestEnded(fraudTestOrder(quantity: 2), OrderStatus::Delivered, OrderDeliveryStatus::Delivered);
        fraudTestEnded(fraudTestOrder(quantity: 3), OrderStatus::Cancelled);

        foreach ([1, 2, 3] as $quantity) {
            fraudTestEnded(fraudTestOrder([], $this->otherCredential, $this->otherSelection, $quantity), OrderStatus::DeliveryFailed, OrderDeliveryStatus::FailedDelivery);
        }

        $this->order = fraudTestOrder(['client' => ['ip' => '103.4.145.20']]);
    });

    it('shows staff the customer across every shop', function () {
        $response = $this->actingAs($this->staff)->getJson(route('admin.orders.customer-history.show', $this->order->public_id))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('scope', 'banij')
            ->assertJsonPath('stats', ['total' => 6, 'delivered' => 1, 'returned' => 3, 'cancelled' => 1, 'incomplete' => 1, 'success_rate' => 25])
            ->assertJsonPath('customer.phone', '+8801712345678')
            ->assertJsonPath('verification.status', 'not_asked')
            ->assertJsonPath('origin.ip', '103.4.145.•••');

        expect(collect($response->json('orders'))->pluck('partner')->unique()->count())->toBe(2)
            ->and($response->json('urls.hold'))->not->toBeNull();
    });

    it('shows a partner only their own orders, and nothing that gives away another shop\'s', function () {
        $response = $this->actingAs($this->account->owner)->getJson(route('orders.customer-history.show', ['website', $this->order->public_id]))
            ->assertOk()
            ->assertJsonPath('scope', 'own')
            ->assertJsonPath('stats.total', 3)
            ->assertJsonPath('stats.returned', 0)
            ->assertJsonPath('origin', null)
            ->assertJsonPath('urls.hold', null)
            ->assertJsonPath('urls.release', null);

        expect($response->getContent())->not->toContain($this->otherAccount->name)
            ->and(collect($response->json('risk.signals'))->pluck('label'))->toContain(__('fraud.signals.elsewhere_bad'))
            ->and(collect($response->json('risk.signals'))->pluck('label')->implode(' '))->not->toContain('3 parcels')
            ->and(collect($response->json('risk.signals'))->pluck('points')->filter()->all())->toBe([]);
    });

    it('is not there for another partner\'s order, a wholesale order, or when staff switched it off', function () {
        $theirs = Order::query()->where('business_account_id', $this->otherAccount->id)->firstOrFail();

        $this->actingAs($this->account->owner)->getJson(route('orders.customer-history.show', ['website', $theirs->public_id]))->assertNotFound();
        $this->postJson(route('orders.customer-history.list', ['website', $theirs->public_id]), ['effect' => 'block'])->assertNotFound();
        $this->getJson(route('admin.orders.customer-history.show', $this->order->public_id))->assertForbidden();

        fraudTestOn(['partner_history' => false]);
        $this->getJson(route('orders.customer-history.show', ['website', $this->order->public_id]))->assertNotFound();
    });

    it('counts a connected store\'s orders, however it wrote the number', function () {
        $account = externalStoreAccount();
        $store = externalStoreConnected($account);
        $external = externalStoreRecordOrder($store, ['customer' => ['name' => 'Ayesha', 'phone' => '01712-345 678', 'email' => null], 'status' => 'delivered']);

        $this->actingAs($account->owner)->getJson(route('orders.customer-history.show', ['external', $external->public_id]))
            ->assertOk()
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.delivered', 1)
            ->assertJsonPath('verification.status', 'external')
            ->assertJsonPath('risk', null);

        $this->actingAs($this->staff)->getJson(route('admin.orders.customer-history.show', $this->order->public_id))->assertJsonPath('stats.total', 7);
    });

    it('lets a partner block a customer in their own shops, unless staff switched that off', function () {
        $url = route('orders.customer-history.list', ['website', $this->order->public_id]);

        $this->actingAs($this->account->owner)->postJson($url, ['effect' => 'block', 'reason' => 'Refused three parcels'])
            ->assertOk()
            ->assertJsonPath('list.state', 'block');
        expect(RiskListEntry::query()->sole()->business_account_id)->toBe($this->account->id);

        $this->postJson($url, ['effect' => 'none'])->assertOk()->assertJsonPath('list.state', null);
        expect(RiskListEntry::query()->count())->toBe(0);

        fraudTestOn(['partner_lists' => false]);
        $this->postJson($url, ['effect' => 'block'])->assertForbidden();
    });

    it('lets a partner decide about a held order only where staff allow it', function () {
        fraudTestPut($this->order, ['status' => OrderStatus::OnHold->value]);
        $this->order->riskAssessment->forceFill(['hold_state' => RiskHoldState::Held, 'resume_status' => OrderStatus::Confirmed])->save();
        $url = route('orders.customer-history.release', ['website', $this->order->public_id]);

        $this->actingAs($this->account->owner)->postJson($url)->assertForbidden();

        fraudTestOn(['partner_review' => true]);
        $this->postJson($url)->assertOk();
        expect($this->order->refresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('is readable by staff who read orders, and changed only by those who review', function () {
        $courier = testPlatformStaff(PlatformRole::CourierManager);

        $this->actingAs($courier)->getJson(route('admin.orders.customer-history.show', $this->order->public_id))
            ->assertOk()
            ->assertJsonPath('urls.list', null);
        $this->postJson(route('admin.orders.customer-history.list', $this->order->public_id), ['kind' => 'mobile', 'effect' => 'block'])->assertForbidden();
        $this->get(route('admin.fraud-protection.index'))->assertForbidden();
    });

    it('blocks the address an order came from without ever having its address', function () {
        $this->actingAs($this->staff)->postJson(route('admin.orders.customer-history.list', $this->order->public_id), ['kind' => 'ip', 'effect' => 'block'])->assertOk();

        fraudTestSubmit(['client' => ['ip' => '103.4.145.20'], 'customer' => ['phone' => '01912345678']])->assertStatus(422);
        $this->actingAs($this->staff)->postJson(route('admin.orders.customer-history.list', $this->order->public_id), ['kind' => 'device', 'effect' => 'block'])->assertUnprocessable();
    });
});

describe('courier records', function () {
    beforeEach(function () {
        fraudTestOn(['high_at' => 50, 'medium_at' => 20], ['not_verified' => ['enabled' => false]]);
        $this->order = fraudTestOrder();
        $this->check = route('admin.orders.customer-history.check', $this->order->public_id);
    });

    it('asks every switched-on courier once, puts them together and remembers the answer', function () {
        fraudTestSteadfastKeys();
        fraudTestCourier('steadfast');
        fraudTestCourier('pathao', ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'me@example.test', 'password' => 'pathao-pass']);

        Http::fake([
            '*/fraud_check/score/01712345678' => Http::response(['phone' => '01712345678', 'delivery_ratio' => 80, 'cancellation_ratio' => 20, 'volume_band' => 'medium', 'total_reports' => 1, 'fraud_categories' => []]),
            'api-hermes.pathao.com/*' => Http::response(['access_token' => 'pathao-token', 'expires_in' => 3600]),
            'merchant.pathao.com/*' => Http::response(['data' => ['customer' => ['total_delivery' => 10, 'successful_delivery' => 4], 'customer_rating' => 'risky_customer']]),
        ]);

        $this->actingAs($this->staff)->getJson(route('admin.orders.customer-history.show', $this->order->public_id))
            ->assertJsonPath('couriers.available', true)
            ->assertJsonPath('couriers.ask_now', true)
            ->assertJsonPath('couriers.summary', null);
        Http::assertNothingSent();

        $response = $this->postJson($this->check)
            ->assertOk()
            ->assertJsonPath('problems', [])
            ->assertJsonPath('couriers.can_check', false)
            ->assertJsonPath('couriers.summary', ['total' => 10, 'delivered' => 4, 'returned' => 6, 'success_rate' => 40, 'reports' => 1]);

        $records = collect($response->json('couriers.records'))->keyBy('courier');
        expect($records->keys()->sort()->values()->all())->toBe(['pathao', 'steadfast'])
            ->and($records['steadfast'])->toMatchArray(['total' => null, 'success_rate' => 80, 'reports' => 1])
            ->and($records['pathao'])->toMatchArray(['total' => 10, 'delivered' => 4, 'returned' => 6]);

        // What they were sent: our own keys, the number, nothing else about anybody.
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->url(), 'merchant.pathao.com') && $request->data() === ['phone' => '01712345678'] && $request->hasHeader('Authorization', 'Bearer pathao-token'));

        $sent = count(Http::recorded());
        $this->postJson($this->check)->assertOk();
        expect(Http::recorded())->toHaveCount($sent)
            ->and(json_encode(CourierCustomerCheck::query()->get()))->not->toContain('1712345678')
            ->and(AuditLog::query()->where('action', 'fraud_protection.courier_history_checked')->count())->toBe(1);
    });

    it('never calls an unknown customer clean, and never fills in a figure it was not given', function () {
        fraudTestSteadfastKeys();
        fraudTestCourier('steadfast');
        Http::fake(['*/fraud_check/score/*' => Http::response(['phone' => '01712345678', 'delivery_ratio' => null, 'cancellation_ratio' => null, 'volume_band' => 'none', 'total_reports' => 0])]);

        $this->actingAs($this->staff)->postJson($this->check)
            ->assertOk()
            ->assertJsonPath('couriers.summary.success_rate', null)
            ->assertJsonPath('couriers.summary.total', null)
            ->assertJsonPath('couriers.records.0.delivered', null);
    });

    it('says which courier failed, shows the others, and does not remember the failure', function () {
        fraudTestCourier('pathao', ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'me@example.test', 'password' => 'pathao-pass']);
        fraudTestSteadfastKeys();
        fraudTestCourier('steadfast');
        Http::fake([
            'api-hermes.pathao.com/*' => Http::response(['message' => 'The user credentials were incorrect. pathao-pass'], 400),
            '*/fraud_check/score/*' => Http::response(['delivery_ratio' => 90, 'volume_band' => 'low', 'total_reports' => 0]),
        ]);

        $response = $this->actingAs($this->staff)->postJson($this->check)->assertOk()
            ->assertJsonPath('problems.pathao', __('fraud.courier.errors.credentials'))
            ->assertJsonPath('couriers.can_check', true);

        expect($response->json('couriers.records'))->toHaveCount(1)
            ->and($response->getContent())->not->toContain('pathao-pass')
            ->and(CourierCustomerCheck::query()->pluck('provider')->all())->toBe(['steadfast']);
    });

    it('signs in to Pathao again when its token ends early', function () {
        fraudTestCourier('pathao', ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'me@example.test', 'password' => 'pathao-pass']);
        Cache::put('fraud:pathao-token', encrypt('old-token'), 3600);
        Http::fake([
            'api-hermes.pathao.com/*' => Http::response(['access_token' => 'new-token', 'expires_in' => 3600]),
            'merchant.pathao.com/*' => fn (ClientRequest $request) => $request->hasHeader('Authorization', 'Bearer new-token')
                ? Http::response(['data' => ['customer_rating' => 'good_customer']])
                : Http::response([], 401),
        ]);

        $this->actingAs($this->staff)->postJson($this->check)->assertOk()
            ->assertJsonPath('couriers.records.0.total', null)
            ->assertJsonPath('couriers.records.0.rating_label', 'Good customer');
    });

    it('holds a confirmed order when the couriers\' answer makes it risky', function () {
        fraudTestCourier('pathao', ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'me@example.test', 'password' => 'pathao-pass']);
        app(ConfigureFraudProtection::class)->handle($this->staff, [], ['courier_success' => ['enabled' => true, 'limit' => 50, 'points' => 60]]);
        Http::fake([
            'api-hermes.pathao.com/*' => Http::response(['access_token' => 'pathao-token', 'expires_in' => 3600]),
            'merchant.pathao.com/*' => Http::response(['data' => ['customer' => ['total_delivery' => 10, 'successful_delivery' => 2]]]),
        ]);

        $this->actingAs($this->staff)->postJson($this->check)->assertOk()->assertJsonPath('hold.state', 'held');
        expect($this->order->refresh()->status)->toBe(OrderStatus::OnHold);
    });

    it('asks Steadfast about a new order by itself only where switched on', function () {
        fraudTestSteadfastKeys();
        fraudTestCourier('steadfast');
        Http::fake(['*/fraud_check/score/*' => Http::response(['delivery_ratio' => 10, 'volume_band' => 'high', 'total_reports' => 0])]);

        fraudTestOrder(['customer' => ['phone' => '01812345678']]);
        Http::assertNothingSent();

        fraudTestOn(['auto_courier_check' => true], ['courier_success' => ['points' => 60]]);
        expect(fraudTestOrder(['customer' => ['phone' => '01912345678']])->refresh()->status)->toBe(OrderStatus::OnHold);
        Http::assertSentCount(1);
    });

    it('limits how often a partner may ask, and asks nothing where staff switched it off', function () {
        fraudTestSteadfastKeys();
        fraudTestCourier('steadfast');
        Http::fake(['*/fraud_check/score/*' => Http::response([], 500)]);
        $url = route('orders.customer-history.check', ['website', $this->order->public_id]);
        $this->actingAs($this->account->owner);

        foreach (range(1, 40) as $ignored) {
            $this->postJson($url)->assertOk();
        }

        $this->postJson($url)->assertOk()->assertJsonPath('problems.0', __('fraud.courier.too_often'));
        Http::assertSentCount(40);

        fraudTestOn(['partner_courier' => false]);
        $this->postJson($url)->assertForbidden();
        $this->getJson(route('orders.customer-history.show', ['website', $this->order->public_id]))->assertJsonPath('couriers.available', false);
    });
});

describe('the admin page', function () {
    it('opens each tab', function (string $tab, string $prop) {
        fraudTestOn();
        fraudTestOrder();

        $this->actingAs($this->staff)->get(route('admin.fraud-protection.index', ['tab' => $tab, 'view' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/fraud-protection/index')->where('tab', $tab)->has($prop));
    })->with([['orders', 'orders.data.0.score'], ['lists', 'entries.data'], ['rules', 'rules.0'], ['couriers', 'couriers.0'], ['websites', 'websites.data.0']]);

    it('saves switches and rules, with what changed in the audit trail', function () {
        $this->actingAs($this->staff)
            ->put(route('admin.fraud-protection.settings.update'), ['enabled' => '1', 'hold' => '0', 'medium_at' => '30', 'high_at' => '60', 'blocked_action' => 'hold'])
            ->assertSessionHasNoErrors();

        $settings = app(RiskSettings::class);
        expect($settings->enabled())->toBeTrue()
            ->and($settings->on('hold'))->toBeFalse()
            ->and($settings->on('partner_history'))->toBeTrue()
            ->and($settings->number('high_at'))->toBe(60)
            ->and($settings->refusesBlocked())->toBeFalse();

        $rules = [];

        foreach (RiskRule::cases() as $rule) {
            if ($rule->kind() === RiskRule::REFUSE) {
                $rules[$rule->value] = ['enabled' => '1', ...$rule->defaults()];
            }
        }

        $rules['mobile_rate'] = ['enabled' => '0', 'limit' => '9', 'window' => '48'];
        $this->put(route('admin.fraud-protection.rules.update'), ['kind' => 'refuse', 'rules' => $rules])->assertSessionHasNoErrors();

        expect($settings->rule(RiskRule::MobileRate))->toBe(['enabled' => false, 'limit' => 9, 'window' => 48, 'points' => 0])
            ->and($settings->ruleOn(RiskRule::FakeName))->toBeTrue()
            ->and($settings->number('high_at'))->toBe(60);

        expect(AuditLog::query()->where('action', 'fraud_protection.settings_updated')->count())->toBe(2);

        $this->put(route('admin.fraud-protection.settings.update'), ['medium_at' => '80', 'high_at' => '60'])->assertSessionHasErrors('medium_at');
        $this->put(route('admin.fraud-protection.rules.update'), ['kind' => 'refuse', 'rules' => [...$rules, 'mobile_rate' => ['enabled' => '1', 'limit' => '0', 'window' => '1']]])
            ->assertSessionHasErrors('rules.mobile_rate.limit');
    });

    it('switches a courier check on only once that courier\'s keys are saved under Settings → Couriers', function () {
        $url = route('admin.fraud-protection.couriers.update', 'pathao');

        $this->actingAs($this->staff)->put($url, ['enabled' => '1'])->assertSessionHasErrors(['enabled' => __('fraud.courier.pathao_keys_missing')]);

        fraudTestCourier('pathao', ['client_id' => 'id', 'client_secret' => 'super-secret-key', 'username' => 'me@example.test', 'password' => 'pathao-pass']);
        app(SettingsRepository::class)->set(CourierHistorySettings::key('pathao', 'enabled'), false);

        $this->put($url, ['enabled' => '1'])->assertSessionHasNoErrors();
        expect(app(CourierHistorySettings::class)->enabled('pathao'))->toBeTrue()
            ->and($this->get(route('admin.fraud-protection.index', ['tab' => 'couriers']))->getContent())->not->toContain('super-secret-key');

        $this->put(route('admin.fraud-protection.couriers.update', 'steadfast'), ['enabled' => '1'])->assertSessionHasErrors('enabled');
        // BD Courier is gone.
        $this->put(route('admin.fraud-protection.couriers.update', 'bdcourier'), ['enabled' => '1'])->assertNotFound();
    });

    it('adds to and removes from the lists, and finds an entry by its whole number', function () {
        $this->actingAs($this->staff)->post(route('admin.fraud-protection.entries.store'), ['kind' => 'mobile', 'effect' => 'block', 'value' => '12', 'reason' => ''])->assertSessionHasErrors('value');
        $this->post(route('admin.fraud-protection.entries.store'), ['kind' => 'ip', 'effect' => 'block', 'value' => 'x'])->assertSessionHasErrors('value');
        $this->post(route('admin.fraud-protection.entries.store'), ['kind' => 'mobile', 'effect' => 'block', 'value' => '01712345678', 'days' => '7'])->assertSessionHasNoErrors();

        $this->get(route('admin.fraud-protection.index', ['tab' => 'lists', 'search' => '01712-345678']))
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.label', '+8801712345678'));
        $this->get(route('admin.fraud-protection.index', ['tab' => 'lists', 'search' => '01812345678']))
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 0));

        $this->delete(route('admin.fraud-protection.entries.destroy', RiskListEntry::query()->sole()->public_id))->assertSessionHasNoErrors();
        expect(RiskListEntry::query()->count())->toBe(0);
    });

    it('finds a list entry by its reason\'s words in any order or a number in Bangla digits, and a website by its Partner\'s ID', function () {
        $this->actingAs($this->staff)->post(route('admin.fraud-protection.entries.store'), ['kind' => 'mobile', 'effect' => 'block', 'value' => '01712345678', 'reason' => 'Refused three parcels in a row'])->assertSessionHasNoErrors();
        $this->post(route('admin.fraud-protection.entries.store'), ['kind' => 'mobile', 'effect' => 'block', 'value' => '01898765432', 'reason' => 'Fake address'])->assertSessionHasNoErrors();

        foreach (['parcels refused', '০১৭১২৩৪৫৬৭৮'] as $search) {
            $this->get(route('admin.fraud-protection.index', ['tab' => 'lists', 'search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.label', '+8801712345678'));
        }

        Website::factory()->forAccount(websiteTestAccount())->active()->create();
        DB::table('business_accounts')->where('id', $this->account->id)->update(['partner_number' => 'BNJ-P-1226-004321']);

        $this->get(route('admin.fraud-protection.index', ['tab' => 'websites', 'search' => '004321']))
            ->assertInertia(fn (Assert $page) => $page->has('websites.data', 1)->where('websites.data.0.id', $this->website->public_id));
    });

    it('switches the SMS code for one website and leaves the others', function () {
        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();

        $this->actingAs($this->staff)->put(route('admin.fraud-protection.websites.update', $this->website->public_id), ['enabled' => '1'])->assertSessionHasNoErrors();

        expect((bool) $this->website->refresh()->sms_verification_enabled)->toBeTrue()
            ->and((bool) $other->refresh()->sms_verification_enabled)->toBeFalse();
    });

    it('is not for a partner, whatever they have been handed', function () {
        $owner = User::query()->findOrFail($this->account->owner_id ?? $this->account->owner->id);
        $owner->givePermissionTo('fraud_protection.view', 'fraud_protection.edit', 'fraud_protection.manage_settings');

        $this->actingAs($owner)->get(route('admin.fraud-protection.index'))->assertForbidden();
        $this->put(route('admin.fraud-protection.settings.update'), ['enabled' => '1'])->assertForbidden();
    });
});

it('forgets where old orders came from and what couriers said', function () {
    fraudTestOn(['retention_days' => 30]);
    $order = fraudTestOrder(['client' => ['ip' => '103.4.145.20', 'device_id' => str_repeat('z', 20)]]);
    CourierCustomerCheck::query()->create(['mobile_hash' => app(RiskFingerprint::class)->of(RiskListKind::Mobile, '+8801712345678'), 'provider' => 'pathao', 'records' => [], 'checked_at' => now()]);

    $this->travel(31)->days();
    app(ForgetOldRiskData::class)->handle();

    $assessment = $order->riskAssessment->refresh();
    expect($assessment->ip_hash)->toBeNull()
        ->and($assessment->device_hash)->toBeNull()
        ->and($assessment->ip_masked)->toBeNull()
        ->and($assessment->mobile_hash)->not->toBeNull()
        ->and(CourierCustomerCheck::query()->count())->toBe(0);
});
