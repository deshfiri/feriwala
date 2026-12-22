<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockLedger;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Data\SmsResult;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A Partner takes an order for their own customer from Store Orders: priced by
 * the ERP, cash on delivery, confirmed with the code the customer is sent, and
 * never reaching another Partner's storefront.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->sms = collect();

    app()->instance(SmsProvider::class, new class($this->sms) implements SmsProvider
    {
        public function __construct(private Collection $sent) {}

        public function send(SmsMessage $message): SmsResult
        {
            $this->sent->push($message);

            return SmsResult::accepted('test');
        }

        public function balance(): ?string
        {
            return null;
        }

        public function name(): string
        {
            return 'spy';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function requiredConfiguration(): array
        {
            return [];
        }

        public function missingConfiguration(): array
        {
            return [];
        }
    });

    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->chain = addressTestLocationChain();
    $this->partner = $this->account->owner;
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Alpha shop', 'sms_verification_enabled' => true]);
    $this->selection = partnerOrderTestSelection($this->website);
    websiteTestOwnsSelection($this->selection, 20);

    // A Conditional account's wallet must cover each order's wholesale price
    // and delivery charge (AccountTypeRules); this one always can.
    $this->wallet = websiteTestWallet($this->account, '100000.00');
});

describe('a Conditional account\'s wallet', function () {
    it('refuses a manual order the wallet cannot cover, with the amounts and Add Balance', function () {
        // Leave 59: the order's own stock costs nothing more, but delivery is 60.
        app(WalletService::class)->debit(
            $this->wallet,
            LedgerTransactionType::ServiceFeeDebit,
            Money::fromDecimal('99941.00', Currency::BDT),
            new PostingContext(source: 'test', description: 'Spend'),
        );

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())
            ->assertStatus(422)
            ->assertSee('Not enough balance')
            ->assertSee('59.00');

        expect(partnerOrderTestOrders()->count())->toBe(0)
            ->and($this->wallet->refresh()->usableBalance()->toDecimal())->toBe('59.00');
    });
});

function partnerOrderTestSelection(Website $website): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function partnerOrderTestBody(array $overrides = []): array
{
    return array_replace([
        'storefront' => test()->website->public_id,
        'token' => (string) Str::uuid(),
        'customer_name' => 'Ayesha Rahman',
        'customer_phone' => '01712-345678',
        'division_id' => test()->chain['division']->id,
        'district_id' => test()->chain['district']->id,
        'upazila_id' => test()->chain['upazila']->id,
        'union_id' => test()->chain['union']->id,
        'line1' => 'House 12, Road 3',
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2]],
    ], $overrides);
}

/** The storefront orders only: owning stock in the setup is itself a wholesale order. */
function partnerOrderTestOrders(): Builder
{
    return Order::query()->where('source', OrderSource::Website);
}

function partnerOrderTestCode(): string
{
    $body = (string) (test()->sms->last()->body ?? '');

    preg_match_all('/(?<![\d-])(\d{6})(?![\d-])/', $body, $matches);

    expect($matches[1])->not->toBeEmpty();

    return (string) end($matches[1]);
}

/** The manual-entry quote for two of the default selection, to `$district` when given. */
function partnerOrderTestQuote(?BdLocation $district = null, ?BdLocation $division = null): TestResponse
{
    return test()->actingAs(test()->partner)->postJson(route('store-orders.quote'), array_filter([
        'storefront' => test()->website->public_id,
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2]],
        'division_id' => $division?->id,
        'district_id' => $district?->id,
    ], fn ($value) => $value !== null));
}

describe('the delivery charge (D37)', function () {
    beforeEach(function () {
        // Outside Dhaka is the ৳60 rule set above; Inside Dhaka ৳80.
        deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
        $this->geo = deliveryTestDhakaGeography();
    });

    it('charges Outside Dhaka once, freezes how it was reached, and collects it on delivery', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            // Five pieces still pay one delivery charge.
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 5]],
        ]))->assertSessionHasNoErrors();

        $order = partnerOrderTestOrders()->sole();

        expect($order->delivery->toDecimal())->toBe('60.00')
            ->and($order->subtotal->toDecimal())->toBe('13000.00')
            ->and($order->total->toDecimal())->toBe('13060.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::OutsideDhaka)
            ->and($order->delivery_district_id)->toBe($this->chain['district']->id)
            ->and($order->delivery_fee_rule_id)->toBe(FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->value('id'))
            ->and($order->delivery_tax?->toDecimal())->toBe('0.00')
            ->and($order->delivery_tax_mode)->not->toBeNull()
            // Cash on delivery collects the whole total, delivery included.
            ->and($order->payment?->amount->toDecimal())->toBe('13060.00');
    });

    it('charges Inside Dhaka for an address in Dhaka district', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'division_id' => $this->geo['dhaka_division']->id,
            'district_id' => $this->geo['dhaka']->id,
            'upazila_id' => $this->geo['dhaka_north']->id,
            'union_id' => null,
        ]))->assertSessionHasNoErrors();

        $order = partnerOrderTestOrders()->sole();

        expect($order->delivery->toDecimal())->toBe('80.00')
            ->and($order->total->toDecimal())->toBe('5280.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::InsideDhaka);
    });

    it('quotes the goods until a district is picked, then the area and its charge', function () {
        partnerOrderTestQuote()
            ->assertOk()
            ->assertJsonPath('data.subtotal.amount', '5200.00')
            ->assertJsonPath('data.delivery', null)
            ->assertJsonPath('data.total', null);

        partnerOrderTestQuote($this->geo['dhaka'], $this->geo['dhaka_division'])
            ->assertOk()
            ->assertJsonPath('data.delivery.amount', '80.00')
            ->assertJsonPath('data.delivery_area.code', 'inside_dhaka')
            ->assertJsonPath('data.total.amount', '5280.00');

        partnerOrderTestQuote($this->geo['gazipur'], $this->geo['dhaka_division'])
            ->assertOk()
            ->assertJsonPath('data.delivery_area.code', 'outside_dhaka')
            ->assertJsonPath('data.total.amount', '5260.00');

        // A district that does not belong to the division picked is refused.
        partnerOrderTestQuote($this->geo['chattogram'], $this->geo['dhaka_division'])->assertJsonValidationErrors('district_id');
    });

    it('quotes and places by an area of the address list alone (D46)', function () {
        deliveryTestRate(FeeType::CustomerDeliverySubDhaka, '100.00');
        AddressArea::query()->create(['area_key' => 'area:26:savar', 'district_id' => $this->geo['dhaka']->id, 'name_en' => 'Savar', 'zone' => 'sub_dhaka']);

        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'area_id' => 'area:26:savar',
        ])->assertOk()
            ->assertJsonPath('data.delivery.amount', '100.00')
            ->assertJsonPath('data.delivery_area.code', 'sub_dhaka');

        $body = array_diff_key(partnerOrderTestBody(), array_flip(['division_id', 'district_id', 'upazila_id', 'union_id']));

        $this->actingAs($this->partner)->post(route('store-orders.store'), [...$body, 'area_id' => 'area:26:nowhere'])->assertSessionHasErrors('area_id');
        $this->actingAs($this->partner)->post(route('store-orders.store'), [...$body, 'area_id' => 'area:26:savar'])->assertSessionHasNoErrors();

        $order = partnerOrderTestOrders()->sole();

        expect($order->delivery_area)->toBe(DeliveryArea::SubDhaka)
            ->and($order->total->toDecimal())->toBe('5300.00')
            ->and($order->shipping_address)->toMatchArray(['city' => 'Savar', 'district' => 'Dhaka', 'area_id' => 'area:26:savar']);
    });

    it('shows and charges a rate set to zero as free delivery', function () {
        app(ManageDeliveryCharges::class)->set(testPlatformStaff(PlatformRole::SuperAdmin), FeeType::WebsiteDelivery, Money::fromDecimal('0.00'));

        partnerOrderTestQuote($this->chain['district'])
            ->assertOk()
            ->assertJsonPath('data.delivery.amount', '0.00')
            ->assertJsonPath('data.delivery_free', true);

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody());

        expect(partnerOrderTestOrders()->sole()->hasFreeDelivery())->toBeTrue();
    });

    it('ignores a delivery charge the browser sends', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'delivery' => '0.00', 'shipping' => '0.00', 'total' => '1.00',
        ]));

        expect(partnerOrderTestOrders()->sole()->delivery->toDecimal())->toBe('60.00');
    });

    it('fails closed when the area has no rate', function () {
        FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->update(['is_active' => false]);

        partnerOrderTestQuote($this->chain['district'])->assertJsonValidationErrors('items');

        $this->actingAs($this->partner)
            ->post(route('store-orders.store'), partnerOrderTestBody())
            ->assertSessionHasErrors(['items' => 'Delivery charge is not configured. Please try again later.']);

        expect(partnerOrderTestOrders()->exists())->toBeFalse();
    });

    it('asks the partner to look again when the total moved since they saw it', function () {
        $this->actingAs($this->partner)
            ->post(route('store-orders.store'), partnerOrderTestBody(['expected_total' => '5200.00']))
            ->assertSessionHasErrors(['expected_total' => __('store_orders.create.total_changed')]);

        expect(partnerOrderTestOrders()->exists())->toBeFalse();

        $this->actingAs($this->partner)
            ->post(route('store-orders.store'), partnerOrderTestBody(['expected_total' => '5260.00']))
            ->assertSessionHasNoErrors();

        expect(partnerOrderTestOrders()->count())->toBe(1);
    });

    it('keeps an order\'s delivery charge when the rate changes afterwards', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody());
        $order = partnerOrderTestOrders()->sole();

        app(ManageDeliveryCharges::class)->set(testPlatformStaff(PlatformRole::SuperAdmin), FeeType::WebsiteDelivery, Money::fromDecimal('90.00'));

        $order->refresh();

        expect($order->delivery->toDecimal())->toBe('60.00')
            ->and($order->total->toDecimal())->toBe('5260.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::OutsideDhaka)
            // Its own savepoint, so the refused update does not abort the test's transaction.
            ->and(fn () => DB::transaction(fn () => $order->forceFill(['delivery_area' => DeliveryArea::InsideDhaka])->save()))->toThrow(QueryException::class);

        // The next order pays the new rate.
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody(['token' => (string) Str::uuid()]));

        expect(partnerOrderTestOrders()->latest('id')->first()->delivery->toDecimal())->toBe('90.00');
    });
});

describe('placing the order', function () {
    it('takes a cash-on-delivery order at the ERP\'s own price and holds the stock', function () {
        $response = $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody());

        $order = partnerOrderTestOrders()->sole();

        $response->assertRedirect(route('store-orders.show', $order->public_id));

        expect($order->source)->toBe(OrderSource::Website)
            ->and($order->status)->toBe(OrderStatus::CustomerVerificationPending)
            ->and($order->business_account_id)->toBe($this->account->id)
            ->and($order->website_id)->toBe($this->website->id)
            ->and($order->total->toDecimal())->toBe('5260.00')
            ->and($order->customer['mobile'])->toBe('+8801712345678')
            ->and($order->shipping_address['city'])->toBe('Test Upazila')
            ->and($order->shipping_address['district'])->toBe('Test District')
            ->and($order->shipping_address['division'])->toBe('Test Division')
            ->and($order->shipping_address['union'])->toBe('Test Union')
            ->and($order->shipping_address['line1'])->toBe('House 12, Road 3')
            ->and($order->items()->count())->toBe(1)
            ->and($order->items()->sole()->stock_reservation_id)->not->toBeNull();
    });

    it('ignores any price the browser sends', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'unit_price' => '1.00', 'total' => '1.00',
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2, 'unit_price' => '1.00']],
        ]))->assertRedirect();

        expect(partnerOrderTestOrders()->sole()->total->toDecimal())->toBe('5260.00');
    });

    it('takes a seller\'s discount off the goods, shared exactly across the lines, and leaves delivery as the platform sets it', function () {
        $second = partnerOrderTestSelection($this->website);
        websiteTestOwnsSelection($second, 20);

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'discount' => '100.01',
            'items' => [
                ['sku' => $this->selection->product->sku, 'quantity' => 2],
                ['sku' => $second->product->sku, 'quantity' => 1],
            ],
        ]))->assertSessionHasNoErrors();

        $order = partnerOrderTestOrders()->sole()->load('items', 'payment');

        // 2 × 2600 + 1 × 2600 = 7800.00, less 100.01, plus the platform's 60.00 delivery.
        expect($order->subtotal->toDecimal())->toBe('7800.00')
            ->and($order->discount->toDecimal())->toBe('100.01')
            ->and($order->delivery->toDecimal())->toBe('60.00')
            ->and($order->total->toDecimal())->toBe('7759.99')
            ->and($order->payment->amount->toDecimal())->toBe('7759.99')
            ->and($order->items->reduce(fn ($sum, $item) => bcadd($sum, $item->discount->toDecimal(), 2), '0.00'))->toBe('100.01')
            ->and($order->items->reduce(fn ($sum, $item) => bcadd($sum, $item->line_total->toDecimal(), 2), '0.00'))->toBe('7699.99');
    });

    it('refuses a discount that is as much as the goods, and makes no order', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'discount' => '5200.00',
        ]))->assertSessionHasErrors('discount');

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'discount' => 'abc',
        ]))->assertSessionHasErrors('discount');

        expect(partnerOrderTestOrders()->count())->toBe(0);
    });

    it('is one order however many times the same form is sent', function () {
        $body = partnerOrderTestBody();

        $this->actingAs($this->partner)->post(route('store-orders.store'), $body);
        $this->actingAs($this->partner)->post(route('store-orders.store'), $body);

        expect(partnerOrderTestOrders()->count())->toBe(1);
    });

    it('refuses a product that is not on sale, with the reason, and makes no order', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'items' => [['sku' => 'NOT-A-SKU', 'quantity' => 1]],
        ]))->assertSessionHasErrors('items');

        expect(partnerOrderTestOrders()->count())->toBe(0);
    });

    it('refuses a mobile number that cannot be resolved', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'customer_phone' => '12345',
        ]))->assertSessionHasErrors('customer_phone');

        expect(partnerOrderTestOrders()->count())->toBe(0);
    });

    it('refuses a district that is not inside the chosen division, and makes no order', function () {
        $other = addressTestLocationChain();

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody([
            'district_id' => $other['district']->id,
        ]))->assertSessionHasErrors('district_id');

        expect(partnerOrderTestOrders()->count())->toBe(0);
    });

    it('needs the customer, an address and at least one product', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), [
            'storefront' => $this->website->public_id, 'token' => (string) Str::uuid(),
        ])->assertSessionHasErrors(['customer_name', 'customer_phone', 'division_id', 'district_id', 'upazila_id', 'line1', 'items']);
    });
});

describe('what the form is told', function () {
    it('lists the storefront\'s products and quotes the price on the server', function () {
        $this->actingAs($this->partner)->getJson(route('store-orders.products', ['storefront' => $this->website->public_id]))
            ->assertOk()
            ->assertJsonPath('data.0.sku', $this->selection->product->sku)
            ->assertJsonPath('data.0.price.amount', '2600.00');

        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'district_id' => $this->chain['district']->id,
            'total' => '1.00',
        ])->assertOk()
            ->assertJsonPath('data.subtotal.amount', '5200.00')
            ->assertJsonPath('data.delivery.amount', '60.00')
            ->assertJsonPath('data.total.amount', '5260.00');
    });

    it('quotes with the discount taken off', function () {
        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'district_id' => $this->chain['district']->id,
            'discount' => '200.00',
        ])->assertOk()
            ->assertJsonPath('data.discount.amount', '200.00')
            ->assertJsonPath('data.total.amount', '5060.00');

        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'discount' => '9999.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('discount');
    });

    it('puts the same button on the Partner\'s main Orders list', function () {
        $this->actingAs($this->partner)->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/index')
                ->has('creatable_storefronts', 1)
                ->where('creatable_storefronts.0.value', $this->website->public_id)
                ->where('create_urls.store', route('store-orders.store')));
    });

    it('offers the button only for storefronts the person may run', function () {
        $this->actingAs($this->partner)->get(route('orders.storefront'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('creatable_storefronts', 1)
                ->where('creatable_storefronts.0.value', $this->website->public_id));
    });
});

describe('keeping to the Partner\'s own storefronts', function () {
    it('is a 404 on another Partner\'s storefront, for the picker, the price and the order', function () {
        $stranger = websiteTestAccount(extra: [
            PackageFeature::PartnerSellingEnabled->value => '1',
            PackageFeature::ProductPublishLimit->value => null,
        ])->owner;

        $this->actingAs($stranger)->getJson(route('store-orders.products', ['storefront' => $this->website->public_id]))->assertNotFound();
        $this->actingAs($stranger)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 1]],
        ])->assertNotFound();
        $this->actingAs($stranger)->post(route('store-orders.store'), partnerOrderTestBody())->assertNotFound();

        expect(partnerOrderTestOrders()->count())->toBe(0);
    });
});

describe('confirming with the customer\'s code', function () {
    it('confirms the order with the code the customer was sent, and refuses a wrong one', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody());
        $order = partnerOrderTestOrders()->sole();

        $this->actingAs($this->partner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.confirm_with_code', true));

        $this->actingAs($this->partner)->post(route('store-orders.confirm', $order->public_id), ['code' => '000000'])
            ->assertSessionHasErrors('code');
        expect($order->refresh()->status)->toBe(OrderStatus::CustomerVerificationPending);

        $this->actingAs($this->partner)->post(route('store-orders.confirm', $order->public_id), ['code' => partnerOrderTestCode()])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);

        $this->actingAs($this->partner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.confirm_with_code', false));
    });

    it('is a 404 for another Partner\'s order', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody());
        $order = partnerOrderTestOrders()->sole();

        $stranger = websiteTestAccount()->owner;

        $this->actingAs($stranger)->post(route('store-orders.confirm', $order->public_id), ['code' => partnerOrderTestCode()])->assertNotFound();
        $this->actingAs($stranger)->post(route('store-orders.resend-code', $order->public_id))->assertNotFound();
        expect($order->refresh()->status)->toBe(OrderStatus::CustomerVerificationPending);
    });
});

/*
 * The Partner's manual order (D68): a cash-on-delivery order reads as cash
 * still to collect, never the payment record's "draft"; a storefront coupon
 * prices it as at the shop's checkout; and until processing the Partner may
 * change its products, at the storefront's own prices.
 */
describe('a manual order after it is placed', function () {
    it('shows a cash-on-delivery order\'s payment as cash to collect, not a draft', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();

        $this->actingAs($this->partner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment', 'cod_pending'));
    });

    it('prices a storefront coupon, places the order with it, and says why a code does not apply', function () {
        WebsiteCoupon::query()->create([
            'website_id' => $this->website->id,
            'code' => 'EID10',
            'type' => 'percent',
            'currency_code' => 'BDT',
            'percent_off' => '10',
        ]);

        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'coupon_code' => 'EID10',
        ])->assertOk()
            ->assertJsonPath('data.coupon', 'EID10')
            ->assertJsonPath('data.discount.amount', '520.00');

        $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'coupon_code' => 'NOPE',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['coupon_code' => __('store_orders.create.coupon_refused.unknown')]);

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody(['coupon_code' => 'EID10']))
            ->assertSessionHasNoErrors();

        $order = partnerOrderTestOrders()->sole();
        expect($order->discount->toDecimal())->toBe('520.00')
            ->and($order->coupon_code)->toBe('EID10');
    });

    it('lets the Partner change the products before processing, priced by the server, as one revision', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();
        $line = $order->items()->sole();
        $before = $order->total->toDecimal();

        $this->actingAs($this->partner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('editor.amend.lines.0.id', $line->public_id)
                ->where('editor.amend.can.revise_prices', true)
                ->where('editor.amend.can.edit_delivery', false)
                ->where('editor.amend.urls.save', route('store-orders.lines', $order->public_id)));

        $this->actingAs($this->partner)->postJson(route('store-orders.lines.preview', $order->public_id), [
            'lines' => [['id' => $line->public_id, 'quantity' => 3]],
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.ok', true);

        expect($order->refresh()->items()->sole()->quantity)->toBe(2);

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'lines' => [['id' => $line->public_id, 'quantity' => 3]],
            'reason' => 'The customer asked for one more.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $order->refresh();
        expect($order->items()->where('quantity', 3)->count())->toBe(1)
            ->and($order->total->toDecimal())->not->toBe($before)
            ->and($order->revisions()->sole()->requested_by)->toBe($this->partner->id);
    });

    it('lets the Partner set a price and a discount within Banij\'s limits, with the customer and address in the same save', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();
        $line = $order->items()->sole();

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'customer' => ['name' => 'Ayesha R.'],
            'lines' => [['id' => $line->public_id, 'quantity' => 2, 'unit_price' => '2800.00']],
            'discount' => '300.00',
            'reason' => 'Agreed a new price with the customer.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $order->refresh();
        expect($order->items()->sole()->unit_price->toDecimal())->toBe('2800.00')
            ->and($order->discount->toDecimal())->toBe('300.00')
            ->and($order->customer['name'])->toBe('Ayesha R.')
            ->and($order->revisions()->count())->toBe(1);
    });

    it('refuses a Partner price outside Banij\'s limits, a discount under the minimum, and the delivery charge', function (array $change, string $field) {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();
        $line = $order->items()->sole();
        $before = $order->total->toDecimal();

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'lines' => [['id' => $line->public_id, 'quantity' => 2, 'unit_price' => $change['price'] ?? null]],
            ...array_diff_key($change, ['price' => true]),
            'reason' => 'Trying a price of my own.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors($field);

        expect($order->refresh()->total->toDecimal())->toBe($before)
            ->and($order->revisions()->count())->toBe(0);
    })->with([
        'below the lowest price' => [['price' => '1.00'], 'lines'],
        'above the highest price' => [['price' => '4500.00'], 'lines'],
        'a discount under the minimum' => [['discount' => '1500.00'], 'discount'],
        'the delivery charge' => [['delivery' => '0.00'], 'delivery'],
    ]);

    it('never lets a Partner price make an order of Banij\'s stock lose money, even with no lowest price set', function () {
        $this->selection->product->forceFill(['minimum_selling_price' => null])->save();

        // Banij's own stock: the Partner's own units are never charged their cost
        // again, so a low price on them loses Banij nothing (formula 4, 2026-12-14).
        app(PartnerStock::class)->reverse($this->account, $this->selection->product_id, null, 20);
        $warehouse = Warehouse::query()->first() ?? Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
        $central = StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->selection->product_id]);
        app(StockLedger::class)->move($central, null, StockBucket::Available, 20, StockMovementType::Adjustment);

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();
        $line = $order->items()->sole();

        expect($line->stockReservation->isPartnerSourced())->toBeFalse();

        $this->actingAs($this->partner)->postJson(route('store-orders.lines.preview', $order->public_id), [
            'lines' => [['id' => $line->public_id, 'quantity' => 2, 'unit_price' => '100.00']],
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.refusal', 'account_price_below_cost');

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'lines' => [['id' => $line->public_id, 'quantity' => 2, 'unit_price' => '100.00']],
            'reason' => 'Selling it off cheap.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('lines');

        expect($order->refresh()->items()->sole()->unit_price->toDecimal())->toBe($line->unit_price->toDecimal());
    });

    it('keeps the name, mobile number and address filled in when the Partner edits the order', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();

        $this->actingAs($this->partner)->postJson(route('store-orders.lines.preview', $order->public_id), [
            'customer' => ['name' => ''],
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.refusal', 'name_required');

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'customer' => ['mobile' => ''],
            'reason' => 'Removing the phone number.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('customer.mobile');

        expect($order->refresh()->revisions()->count())->toBe(0);
    });

    it('never lets the Partner change products after processing', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();

        // Confirmed, then into processing, the way an order really moves.
        $order->refresh()->moveTo(OrderStatus::Confirmed, StatusChange::bySystem('Confirmed for the test.'), OrderStatusChangeSource::System);
        $order->refresh()->moveTo(OrderStatus::Processing, StatusChange::bySystem('Processing for the test.'), OrderStatusChangeSource::System);

        $this->actingAs($this->partner)->post(route('store-orders.lines', $order->public_id), [
            'lines' => [['id' => $order->items()->sole()->public_id, 'quantity' => 1]],
            'reason' => 'Too late, it is being packed.',
            'base_revision' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('revision');
    });

    it('shows each product with its photo on the order page, and offers no separate Change products', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOrderTestBody())->assertSessionHasNoErrors();
        $order = partnerOrderTestOrders()->sole();

        $this->actingAs($this->partner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->has('order.items.0.image')
                ->where('order.items.0.id', $order->items()->sole()->public_id)
                ->where('order.totals.total.amount', $order->total->toDecimal())
                ->missing('editor.lines'));
    });
});
