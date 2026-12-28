<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Actions\SetDeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Models\Category;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockReservations;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\DomainRoutingStatus;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\StorefrontRequest;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Notifications\Orders\WebsiteOrderPaid;
use App\Notifications\Website\StorefrontVerificationCode;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Orders arriving from a partner website (contract §6.1, §6.1.1, §6.1.2, §6.2,
 * §17.3, P5-21, P5-23, P5-30).
 *
 * The ERP prices the order itself, holds the stock, opens the payment and
 * refuses anything it cannot verify. The same request never becomes two orders.
 */
beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->gateway = new ArrayObject(['reachable' => true]);
    $this->validation = new ArrayObject(['status' => 'VALID', 'currency_amount' => '5260.00', 'currency_type' => 'BDT']);

    Http::fake(function (ClientRequest $request) {
        if (str_contains($request->url(), 'gwprocess')) {
            if (! $this->gateway['reachable']) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']);
        }

        return Http::response($this->validation->getArrayCopy());
    });

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'shop.test']);

    [$this->credential, $this->secret] = storefrontCredential($this->website, [
        CredentialScope::OrdersWrite, CredentialScope::OrdersRead, CredentialScope::CustomersWrite,
    ]);

    // 26 taka a kettle, 60 taka delivery: two kettles come to 5,260 taka.
    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.test/feriwala/webhooks');

    $this->selection = websiteOrderSelection($this->website, 260000);
    $this->stock = websiteOrderStock($this->selection, 20);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);
});

/**
 * A published selection on a website, at its own selling price.
 */
function websiteOrderSelection(Website $website, int $priceMinor, array $productAttributes = []): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct([
            'category_id' => Category::query()->where('is_active', true)->value('id')
                ?? Category::create(['name' => 'Kitchen', 'slug' => 'kitchen-'.Str::lower(Str::random(6)), 'is_active' => true])->id,
            ...$productAttributes,
        ])->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        // `$priceMinor` keeps its old poisha-shorthand name so call sites do
        // not all need to change, but it is converted to exact Taka once,
        // here, via bcmath — never scaled at the column or the cast (D26).
        'price' => Money::fromDecimal(bcdiv((string) $priceMinor, '100', 2), Currency::BDT),
        'published_at' => now(),
    ]);
}

/**
 * The units the selection's owner bought — a paid wholesale purchase, through the
 * real credit — and the stock row they sit in (D34).
 */
function websiteOrderStock(WebsiteProduct $selection, int $units): PartnerStockItem
{
    $account = BusinessAccount::query()->findOrFail($selection->business_account_id);

    websiteTestOwns($account, $selection->product, $units);

    return app(PartnerStock::class)->itemFor($account, $selection->product_id, null);
}

/**
 * An order as a storefront submits it, priced the way the ERP would price it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function websiteOrderBody(array $overrides = []): array
{
    $money = fn (string $amount) => ['amount' => $amount, 'currency' => 'BDT'];

    return array_replace_recursive([
        'storefront_order_reference' => 'SF-2026-000481',
        'placed_at' => now()->toIso8601String(),
        'customer' => [
            'name' => 'Ayesha Rahman',
            'phone' => '01712-345678',
            'email' => 'ayesha@example.test',
            'storefront_customer_reference' => 'cus_8813',
            'is_guest' => true,
        ],
        'shipping_address' => [
            'line1' => 'House 12, Road 5',
            'city' => 'Dhaka',
            'district' => 'Dhaka',
            'postcode' => '1216',
            'country' => 'BD',
            // The structured area prices the delivery (D37); the text above never does.
            'area_id' => deliveryTestAreaId(),
        ],
        'items' => [
            ['sku' => test()->selection->product->sku, 'quantity' => 2, 'unit_price' => $money('2600.00')],
        ],
        'totals' => [
            'subtotal' => $money('5200.00'),
            'discount' => $money('0.00'),
            'shipping' => $money('60.00'),
            'tax' => $money('0.00'),
            'grand_total' => $money('5260.00'),
        ],
        'payment' => ['method' => 'online'],
    ], $overrides);
}

/**
 * Submit an order over the signed API.
 *
 * @param  array<string, mixed>  $overrides
 */
function websiteOrderSubmit(array $overrides = [], ?string $key = null, ?array $body = null, ?Website $website = null, ?array $credential = null): TestResponse
{
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];
    $payload = json_encode($body ?? websiteOrderBody($overrides));

    return storefrontCall(
        $record,
        $secret,
        'orders',
        method: 'POST',
        body: (string) $payload,
        overrides: ['headers' => ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Content-Type' => 'application/json']],
    );
}

function websiteOrderIpn(string $reference, string $valId = 'val-1'): array
{
    $fields = ['tran_id' => $reference, 'val_id' => $valId, 'status' => 'VALID'];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    return $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ];
}

function websiteOrderPay(Order $order): void
{
    test()->post(route('webhooks.payment', 'sslcommerz'), websiteOrderIpn((string) $order->payment?->reference));
}

/**
 * An order body claiming `$shipping` for delivery to `$area`, two kettles.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function storefrontDeliveryBody(string $area, string $shipping, array $overrides = []): array
{
    return array_replace_recursive([
        'shipping_address' => ['area_id' => $area],
        'totals' => [
            'shipping' => ['amount' => $shipping, 'currency' => 'BDT'],
            'grand_total' => ['amount' => bcadd('5200.00', $shipping, 2), 'currency' => 'BDT'],
        ],
    ], $overrides);
}

describe('the delivery charge on a storefront order (D37)', function () {
    beforeEach(function () {
        // Outside Dhaka is the ৳60 rule set above; Inside Dhaka ৳80.
        deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
        $this->geo = deliveryTestDhakaGeography();
        $this->inside = DeliveryAreas::publicId($this->geo['dhaka_north']);
        $this->gazipur = DeliveryAreas::publicId($this->geo['gazipur']);
    });

    it('charges Inside Dhaka for an address in Dhaka district, freezes how, and asks the gateway for the whole total', function () {
        websiteOrderQuote(['delivery' => ['area_id' => $this->inside]])
            ->assertOk()
            ->assertJsonPath('data.delivery.status', 'priced')
            ->assertJsonPath('data.delivery.area.code', 'inside_dhaka')
            ->assertJsonPath('data.delivery.area.label', 'Inside Dhaka')
            ->assertJsonPath('data.delivery.is_free', false)
            ->assertJsonPath('data.shipping.amount', '80.00')
            ->assertJsonPath('data.grand_total.amount', '5280.00')
            ->assertJsonMissingPath('data.delivery.rule');

        websiteOrderSubmit(storefrontDeliveryBody($this->inside, '80.00'))->assertCreated()
            ->assertJsonPath('totals.shipping.amount', '80.00');

        $order = websiteTestOrders()->sole();

        expect($order->delivery->toDecimal())->toBe('80.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::InsideDhaka)
            ->and($order->delivery_district_id)->toBe($this->geo['dhaka']->id)
            ->and($order->delivery_fee_rule_id)->toBe(FeeRule::query()->where('fee_type', FeeType::CustomerDeliveryInsideDhaka->value)->value('id'))
            ->and($order->delivery_tax?->toDecimal())->toBe('0.00')
            ->and($order->total->toDecimal())->toBe('5280.00')
            ->and($order->payment?->amount->toDecimal())->toBe('5280.00');
    });

    it('charges Outside Dhaka for another district of Dhaka division', function () {
        websiteOrderQuote(['delivery' => ['area_id' => $this->gazipur]])
            ->assertOk()
            ->assertJsonPath('data.delivery.area.code', 'outside_dhaka')
            ->assertJsonPath('data.shipping.amount', '60.00');

        websiteOrderSubmit(storefrontDeliveryBody($this->gazipur, '60.00'))->assertCreated();

        expect(websiteTestOrders()->sole()->delivery_area)->toBe(DeliveryArea::OutsideDhaka);
    });

    it('prices only the goods until there is an address, and never places an order without one', function () {
        websiteOrderQuote(['delivery' => ['area_id' => null]])
            ->assertOk()
            ->assertJsonPath('data.subtotal.amount', '5200.00')
            ->assertJsonPath('data.shipping', null)
            ->assertJsonPath('data.grand_total', null)
            ->assertJsonPath('data.delivery.status', 'address_required')
            ->assertJsonPath('data.payment.cod.eligible', false);

        websiteOrderSubmit(['shipping_address' => ['area_id' => null]])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'delivery_address_required');

        expect(websiteTestOrders()->exists())->toBeFalse();
    });

    it('refuses an address that stops above its district', function () {
        $division = DeliveryAreas::publicId($this->geo['dhaka_division']);

        websiteOrderQuote(['delivery' => ['area_id' => $division]])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'delivery_address_required');

        websiteOrderSubmit(storefrontDeliveryBody($division, '80.00'))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'delivery_address_required');
    });

    it('fails closed when the area has no rate: "Delivery charge is not configured"', function () {
        FeeRule::query()->where('fee_type', FeeType::CustomerDeliveryInsideDhaka->value)->update(['is_active' => false]);

        websiteOrderQuote(['delivery' => ['area_id' => $this->inside]])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'website_not_accepting_orders')
            ->assertJsonPath('error.details.reason', 'delivery_not_configured');

        websiteOrderSubmit(storefrontDeliveryBody($this->inside, '80.00'))
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'Delivery charge is not configured. Please try again later.');

        expect(websiteTestOrders()->exists())->toBeFalse();
    });

    it('ignores what the storefront claims for delivery: a different figure is refused with the real one', function () {
        websiteOrderSubmit(storefrontDeliveryBody($this->inside, '0.00'))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'price_mismatch')
            ->assertJsonPath('error.details.authoritative.shipping.amount', '80.00')
            ->assertJsonPath('error.details.authoritative.delivery.area.code', 'inside_dhaka');

        expect(websiteTestOrders()->exists())->toBeFalse();
    });

    it('places exactly what the quote said', function () {
        $quote = websiteOrderQuote(['delivery' => ['area_id' => $this->inside]])->assertOk();

        websiteOrderSubmit([...websiteOrderFromQuote($quote), 'shipping_address' => ['area_id' => $this->inside]])->assertCreated();

        expect(websiteTestOrders()->sole()->total->toDecimal())->toBe($quote->json('data.grand_total.amount'));
    });

    it('refuses an order whose rate changed after the quote, with the new figures', function () {
        $quote = websiteOrderQuote(['delivery' => ['area_id' => $this->inside]])->assertOk();

        app(ManageDeliveryCharges::class)->set(User::factory()->create(), FeeType::CustomerDeliveryInsideDhaka, Money::fromDecimal('100.00'));

        websiteOrderSubmit([...websiteOrderFromQuote($quote), 'shipping_address' => ['area_id' => $this->inside]])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'price_mismatch')
            ->assertJsonPath('error.details.authoritative.shipping.amount', '100.00')
            ->assertJsonPath('error.details.authoritative.grand_total.amount', '5300.00');

        expect(websiteTestOrders()->exists())->toBeFalse();
    });

    it('charges once per order, whatever the quantity', function () {
        websiteOrderQuote(['delivery' => ['area_id' => $this->gazipur], 'items' => [['sku' => $this->selection->product->sku, 'quantity' => 7]]])
            ->assertOk()
            ->assertJsonPath('data.shipping.amount', '60.00')
            ->assertJsonPath('data.grand_total.amount', '18260.00');
    });
});

describe('taking the order', function () {
    it('takes a submitted order, prices it, holds its stock and opens its payment', function () {
        $response = websiteOrderSubmit();

        $response->assertCreated()
            ->assertJsonPath('status', OrderStatus::PaymentPending->value)
            // Additive (D50): the one status a tracking page shows.
            ->assertJsonPath('stage', 'pending')
            ->assertJsonPath('stage_label', 'Pending')
            ->assertJsonPath('storefront_order_reference', 'SF-2026-000481')
            // The response carries both the flat-Taka `amount` and the frozen
            // contract's legacy `minor_units` compatibility key (§4.1).
            ->assertJsonPath('totals.grand_total.amount', '5260.00')
            ->assertJsonPath('totals.grand_total.minor_units', 526000)
            ->assertJsonPath('payment.redirect_url', 'https://pay.test/go')
            ->assertJsonPath('items.0.quantity', 2);

        expect($response->json('stock_reservation.expires_at'))->not->toBeNull();

        $order = websiteTestOrders()->sole();
        $line = $order->items()->sole();
        $payment = $order->payment;

        expect($order->source)->toBe(OrderSource::Website)
            ->and($order->website_id)->toBe($this->website->id)
            ->and($order->business_account_id)->toBe($this->account->id)
            ->and($order->placed_by)->toBeNull()
            ->and($order->cart_id)->toBeNull()
            ->and($order->subtotal->toDecimal())->toBe('5200.00')
            ->and($order->delivery->toDecimal())->toBe('60.00')
            ->and($order->total->toDecimal())->toBe('5260.00')
            ->and($order->customer['mobile'])->toBe('+8801712345678')
            ->and($order->shipping_address['city'])->toBe('Dhaka')
            // Nothing was sent, so the billing address is the shipping one.
            ->and($order->billing_address['line1'])->toBe('House 12, Road 5');

        expect($line->sku)->toBe($this->selection->product->sku)
            ->and($line->website_product_id)->toBe($this->selection->id)
            ->and($line->unit_price->toDecimal())->toBe('2600.00')
            ->and($line->line_total->toDecimal())->toBe('5200.00')
            ->and($line->stockReservation->status)->toBe(StockReservationStatus::Active)
            ->and($line->stockReservation->quantity)->toBe(2);

        expect($payment)->not->toBeNull()
            ->and($payment->purpose)->toBe(PaymentPurpose::WebsiteOrder)
            ->and($payment->business_account_id)->toBe($this->account->id)
            ->and($payment->amount->toDecimal())->toBe('5260.00')
            ->and($payment->gateway)->toBe('sslcommerz')
            // Whose gateway was paid is frozen with the payment (D36), never read from the Storefront later.
            ->and($payment->gateway_ownership)->toBe(GatewayOwnership::Platform)
            ->and($payment->funds_destination)->toBe('platform')
            ->and($payment->website_id)->toBe($this->website->id)
            ->and($payment->partner_gateway_configuration_version_id)->toBeNull()
            ->and($payment->expires_at)->not->toBeNull()
            // An order nobody has paid for carries no invoice yet (P4-11).
            ->and($payment->invoice()->exists())->toBeFalse();

        expect($payment->allocations->pluck('type')->map(fn ($type) => $type->value)->all())
            ->toBe(['website_goods', 'delivery_charge']);

        expect($order->statusHistory()->sole()->source->value)->toBe('storefront');

        // The customer is this website's, keyed on the normalised number.
        $customer = WebsiteCustomer::query()->sole();

        expect($customer->website_id)->toBe($this->website->id)
            ->and($customer->mobile)->toBe('+8801712345678')
            ->and($customer->storefront_customer_reference)->toBe('cus_8813')
            ->and($order->website_customer_id)->toBe($customer->id);
    });

    it('takes the order even when the gateway cannot be reached, and opens the payment later', function () {
        $this->gateway['reachable'] = false;

        $response = websiteOrderSubmit();
        $response->assertCreated()->assertJsonPath('payment.redirect_url', null);

        $order = websiteTestOrders()->sole();

        expect($order->status)->toBe(OrderStatus::PaymentPending);

        $this->gateway['reachable'] = true;

        storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id.'/payment-session', method: 'POST', overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid()],
        ])->assertOk()->assertJsonPath('redirect_url', 'https://pay.test/go');
    });

    it('refuses a total that differs by a single poisha, and says what the figures really are', function () {
        /*
         * Deliberately submitted through the frozen contract's legacy
         * `minor_units` request shape (§4.1) — one Taka is still 100 minor
         * units on the way in. The whole `grand_total` object is replaced
         * (rather than merged over the default `amount` one) because the two
         * money shapes are mutually exclusive per field. The refusal's own
         * money objects, though, never pass through the response's
         * legacy-key adapter, so they carry only the flat-Taka `amount`.
         */
        $body = websiteOrderBody();
        $body['totals']['grand_total'] = ['minor_units' => 525999, 'currency' => 'BDT'];

        $response = websiteOrderSubmit(body: $body);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'price_mismatch')
            ->assertJsonPath('error.details.authoritative.grand_total.amount', '5260.00')
            ->assertJsonPath('error.details.submitted_grand_total.amount', '5259.99');

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('refuses a money object naming both the flat-Taka amount and the legacy minor_units key', function () {
        $body = websiteOrderBody();
        $body['totals']['grand_total'] = ['amount' => '5260.00', 'minor_units' => 525999, 'currency' => 'BDT'];

        $response = websiteOrderSubmit(body: $body);

        $response->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        expect($response->json('error.details.fields'))->toHaveKeys([
            'totals.grand_total.amount',
            'totals.grand_total.minor_units',
        ]);

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('refuses a price the storefront made up, and never sells at it', function () {
        $response = websiteOrderSubmit([
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2, 'unit_price' => ['amount' => '1.00', 'currency' => 'BDT']]],
            'totals' => ['subtotal' => ['amount' => '2.00'], 'grand_total' => ['amount' => '62.00']],
        ]);

        $response->assertStatus(422)->assertJsonPath('error.code', 'price_mismatch');
        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('refuses a product this website does not sell, and one it has unpublished', function () {
        websiteOrderSubmit(['items' => [['sku' => 'NOT-A-SKU', 'quantity' => 1, 'unit_price' => ['amount' => '2600.00', 'currency' => 'BDT']]]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'product_unavailable');

        $this->selection->forceFill(['status' => WebsiteProductStatus::Unpublished])->save();

        websiteOrderSubmit()->assertStatus(422)->assertJsonPath('error.code', 'product_unavailable');

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('refuses more units than the stock holds, and says how many are left', function () {
        websiteOrderSubmit([
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 50, 'unit_price' => ['amount' => '2600.00', 'currency' => 'BDT']]],
            'totals' => ['subtotal' => ['amount' => '130000.00'], 'grand_total' => ['amount' => '130060.00']],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'insufficient_stock')
            ->assertJsonPath('error.details.available', 20);

        expect(websiteTestOrders()->count())->toBe(0)
            ->and($this->stock->refresh()->reserved)->toBe(0);
    });

    it('never believes a payment the storefront says is done, and takes no cash on delivery where the shop switched it off', function () {
        websiteOrderSubmit(['payment' => ['method' => 'online', 'status' => 'paid', 'gateway_reference' => 'SSLCZ_TXN_1']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'payment_unverified');

        // Cash on delivery is on by default (426824e5); this shop has switched it off.
        $this->website->forceFill(['payment_config' => ['cod' => ['enabled' => false]]])->save();

        websiteOrderSubmit(['payment' => ['method' => 'cod']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'payment_method_unavailable');

        websiteOrderSubmit(['coupon_code' => 'EID10'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'coupon_not_applicable');

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('refuses a mobile number it cannot resolve, and a return address that is not the shop\'s', function () {
        websiteOrderSubmit(['customer' => ['phone' => '12345']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_mobile_number');

        websiteOrderSubmit(['payment' => ['method' => 'online', 'return_url' => 'https://evil.test/thanks']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'return_url_not_allowed');

        // Recorded on the website but never verified: not the shop's (H8).
        websiteOrderSubmit(['payment' => ['method' => 'online', 'return_url' => 'https://shop.test/thanks']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'return_url_not_allowed');

        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.test']);

        websiteOrderSubmit(['payment' => ['method' => 'online', 'return_url' => 'https://shop.test/thanks']])
            ->assertCreated();
    });

    it('checks the return address again when the customer comes back, and sends them home when it no longer holds', function () {
        $domain = WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.test']);

        websiteOrderSubmit(['payment' => ['method' => 'online', 'return_url' => 'https://shop.test/thanks']])->assertCreated();

        $order = websiteTestOrders()->sole();
        // With no domain serving it, the website has no home of its own (D125):
        // the customer lands on Banij, never on a name that is not the shop's.
        $home = url('/');

        $this->post(route('website-orders.payment.return', $order->public_id))
            ->assertStatus(303)
            ->assertRedirect('https://shop.test/thanks?order='.$order->public_id.'&payment=return');

        // The domain lapses after the order was taken.
        $domain->forceFill(['routing_status' => DomainRoutingStatus::Suspended])->save();

        $this->post(route('website-orders.payment.return', $order->public_id))
            ->assertStatus(303)
            ->assertRedirect($home);

        // The name now serves another website: the customer is never sent there.
        $domain->delete();
        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        WebsiteDomain::factory()->serving()->create(['website_id' => $other->id, 'domain' => 'shop.test']);

        $this->post(route('website-orders.payment.cancelled', $order->public_id))
            ->assertStatus(303)
            ->assertRedirect($home);
    });

    it('refuses an order to a website that is not live', function () {
        $this->website->forceFill(['status' => WebsiteStatus::Maintenance])->save();

        websiteOrderSubmit()->assertStatus(409)->assertJsonPath('error.code', 'website_not_accepting_orders');
    });
});

describe('never twice (contract §4.7, §17.3, P5-21)', function () {
    it('answers a retried key with the answer it gave, and places no second order', function () {
        $key = (string) Str::uuid();
        $body = websiteOrderBody();

        $first = websiteOrderSubmit(key: $key, body: $body)->assertCreated();
        $second = websiteOrderSubmit(key: $key, body: $body)->assertCreated();

        expect($second->getContent())->toBe($first->getContent())
            ->and($second->headers->get('Idempotent-Replay'))->toBe('true')
            ->and(websiteTestOrders()->count())->toBe(1)
            ->and(Payment::query()->where('purpose', PaymentPurpose::WebsiteOrder)->count())->toBe(1)
            ->and(StorefrontRequest::query()->count())->toBe(1)
            // Nor a second of anything the first one wrote.
            ->and(Invoice::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(1)
            ->and(DB::table('order_status_history')->count())->toBe(1)
            ->and(WebhookDelivery::query()->count())->toBe(0)
            ->and(LedgerEntry::query()->count())->toBe(0);
    });

    it('refuses the same key carrying a different order', function () {
        $key = (string) Str::uuid();

        websiteOrderSubmit(key: $key)->assertCreated();

        websiteOrderSubmit(['storefront_order_reference' => 'SF-OTHER'], key: $key)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_key_reused');

        expect(websiteTestOrders()->count())->toBe(1);
    });

    it('refuses a second order for one storefront reference, even with a fresh key', function () {
        websiteOrderSubmit()->assertCreated();

        websiteOrderSubmit()
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_storefront_order');

        expect(websiteTestOrders()->count())->toBe(1);
    });

    it('lets two websites use the same storefront reference', function () {
        websiteOrderSubmit()->assertCreated();

        $other = Website::factory()->forAccount($this->account)->active()->create();
        $selection = websiteOrderSelection($other, 260000);
        websiteOrderStock($selection, 10);
        $credential = storefrontCredential($other, [CredentialScope::OrdersWrite, CredentialScope::OrdersRead]);

        $body = websiteOrderBody(['items' => [['sku' => $selection->product->sku, 'quantity' => 2, 'unit_price' => ['amount' => '2600.00', 'currency' => 'BDT']]]]);

        websiteOrderSubmit(body: $body, credential: $credential)->assertCreated();

        expect(websiteTestOrders()->count())->toBe(2)
            ->and(websiteTestOrders()->where('storefront_order_reference', 'SF-2026-000481')->count())->toBe(2);
    });

    it('needs an idempotency key at all', function () {
        $body = (string) json_encode(websiteOrderBody());

        storefrontCall($this->credential, $this->secret, 'orders', method: 'POST', body: $body)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'idempotency_key_required');
    });
});

describe('reading back and cancelling (contract §5.3, §6.1.2)', function () {
    it('shows the order to its own website and nobody else', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id)
            ->assertOk()
            ->assertJsonPath('reference', $order->reference)
            ->assertJsonPath('timeline.0.note', 'Order placed on the website. Waiting for the customer\'s payment.');

        storefrontCall($this->credential, $this->secret, 'orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $other = Website::factory()->forAccount($this->account)->active()->create();
        [$credential, $secret] = storefrontCredential($other, [CredentialScope::OrdersRead, CredentialScope::OrdersWrite]);

        storefrontCall($credential, $secret, 'orders/'.$order->public_id)->assertNotFound();
        storefrontCall($credential, $secret, 'orders')->assertOk()->assertJsonCount(0, 'data');
    });

    it('never shows a staff note or the reason an order was held', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Taken for a test.');
        websiteOrderPay($order);

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold);

        $body = storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id)->assertOk()->getContent();

        expect($body)->not->toContain('could not be committed')
            ->and($body)->toContain('on_hold');
    });

    it('cancels an unpaid order at the customer\'s request and gives the stock back', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id.'/cancellation', method: 'POST', overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid()],
        ])->assertOk()->assertJsonPath('status', OrderStatus::Cancelled->value);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->items()->sole()->stockReservation->status)->toBe(StockReservationStatus::Released)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and($this->stock->refresh()->reserved)->toBe(0);

        expect(WebhookDelivery::query()->where('event_type', WebhookEvent::OrderCancelled->value)->count())->toBe(1);
    });

    it('cancels a paid order into a refund rather than refusing it, before dispatch', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        websiteOrderPay($order);

        expect($order->refresh()->status)->toBe(OrderStatus::Paid);

        storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id.'/cancellation', method: 'POST', overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid()],
        ])->assertOk()->assertJsonPath('status', OrderStatus::RefundPending->value);
    });
});

describe('what a settled payment does (P5-23, P6-15)', function () {
    it('pays the order, keeps the stock held for dispatch, issues the invoice and tells the shop', function () {
        Notification::fake();

        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        websiteOrderPay($order);

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Paid)
            ->and($order->paid_at)->not->toBeNull()
            ->and($order->items()->sole()->stockReservation->status)->toBe(StockReservationStatus::Active)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($order->payment->invoice()->exists())->toBeTrue();

        expect($this->stock->refresh()->reserved)->toBe(2);

        Notification::assertSentTo($this->account->owner, WebsiteOrderPaid::class);

        // The storefront is told, through the delivery system every event uses,
        // and told nothing about a confirmation an online order never needed.
        expect(WebhookDelivery::query()->where('event_type', WebhookEvent::OrderStatusChanged->value)->count())->toBe(1)
            ->and(WebhookDelivery::query()->whereIn('event_type', [
                WebhookEvent::CodConfirmationRequired->value,
                WebhookEvent::CodConfirmed->value,
                WebhookEvent::CodExpired->value,
            ])->count())->toBe(0);
    });

    it('holds a paid order whose stock is gone, for a person to resolve', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        // Somebody released the stock while the payment was still open — the
        // override the contract allows (§6.1.2). The money then arrives.
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Needed for another order.');

        websiteOrderPay($order);

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::OnHold)
            ->and($order->hold_reason)->not->toBeNull()
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Paid)
            // Money arrived, so no invoice is issued for an order nobody can fulfil yet.
            ->and($order->payment->invoice()->exists())->toBeFalse();
    });

    // Late money waited for a person until D146: now a refund for its customer opens by itself.
    it('opens a refund for a payment that lands after the window, and never pays the order', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        $order->payment->forceFill(['expires_at' => now()->subMinute()])->save();

        websiteOrderPay($order);

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::RefundPending)
            ->and($order->paid_at)->toBeNull()
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($order->payment->reconciliation_reason)->not->toBeNull()
            ->and($order->payment->invoice()->exists())->toBeFalse()
            ->and(RefundRequest::query()->where('payment_id', $order->payment_id)->sole()->amount->toDecimal())->toBe($order->payment->amount->toDecimal());
    });
});

describe('when nobody pays (§19.1, P5-23)', function () {
    it('gives the stock back when the window closes, and tells the shop', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        // The window shuts a margin before the stock is released, so a
        // settlement that started in time still finds its stock.
        $this->travelTo($order->payment->expires_at->addMinute());

        $counts = app(ExpireUnpaidOrders::class)->handle();

        $order->refresh();

        expect($counts['expired'])->toBe(1)
            ->and($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->cancellation_reason)->toBe('The time to pay ran out.')
            ->and($order->items()->sole()->stockReservation->status)->toBe(StockReservationStatus::Released)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and($this->stock->refresh()->reserved)->toBe(0);

        expect(WebhookDelivery::query()->where('event_type', WebhookEvent::OrderCancelled->value)->count())->toBe(1);
    });

    it('lets the storefront read the cancelled order back, with the reason in its own words', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();

        $this->travelTo($order->payment->expires_at->addMinute());
        app(ExpireUnpaidOrders::class)->handle();

        $body = storefrontCall($this->credential, $this->secret, 'orders/'.$order->public_id)->assertOk();

        $body->assertJsonPath('status', OrderStatus::Cancelled->value);

        expect(collect($body->json('timeline'))->pluck('note')->last())
            ->toBe('Cancelled because the time to pay ran out. The stock held for it was released.');
    });
});

/** A signed JSON call to this website's API (or another's), with a fresh idempotency key. */
function accountCall(string $path, string $method = 'POST', array $body = [], ?array $credential = null, array $query = []): TestResponse
{
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, $path, $query, method: $method, body: $method === 'GET' ? '' : (string) json_encode($body), overrides: [
        'headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
    ]);
}

/** Ask Banij for a code to `$to` and read it the way the customer would: from the message sent. */
function accountCode(string $channel, string $to, ?array $credential = null): string
{
    accountCall('customers/verification-codes', body: ['channel' => $channel, 'to' => $to], credential: $credential)->assertStatus(202);

    $sent = null;
    Notification::assertSentOnDemand(StorefrontVerificationCode::class, function (StorefrontVerificationCode $notification) use (&$sent) {
        $sent = $notification->code;

        return true;
    });

    return (string) $sent;
}

describe('customer accounts (D53)', function () {
    beforeEach(fn () => Notification::fake());

    it('sends a code to a number in the shop\'s name, charged to the shop, and makes the customer wait before another', function () {
        accountCall('customers/verification-codes', body: ['channel' => 'mobile', 'to' => '01812-000111'])
            ->assertStatus(202)
            ->assertJsonPath('sent', true);

        Notification::assertSentOnDemand(StorefrontVerificationCode::class, fn (StorefrontVerificationCode $sent, array $channels, object $notifiable) => $channels === ['sms']
            && $notifiable->routes['sms'] === '+8801812000111'
            && $sent->shop === $this->website->name
            && $sent->smsBilling() === ['business_account_id' => $this->account->id, 'website_id' => $this->website->id]);

        accountCall('customers/verification-codes', body: ['channel' => 'mobile', 'to' => '+8801812000111'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'code_too_soon')
            ->assertHeader('Retry-After');

        accountCall('customers/verification-codes', body: ['channel' => 'mobile', 'to' => 'not-a-number'])->assertStatus(422);
        accountCall('customers/verification-codes', body: ['channel' => 'email', 'to' => 'nope'])->assertStatus(422);
    });

    it('brings earlier guest orders into an account only once the number is proven', function () {
        websiteOrderSubmit(['storefront_order_reference' => 'SF-GUEST-1'])->assertCreated();
        websiteOrderSubmit(['storefront_order_reference' => 'SF-GUEST-2'])->assertCreated();

        // An account opened without a code is registered but sees none of them.
        $unproven = accountCall('customers', body: [
            'name' => 'Ayesha Rahman', 'phone' => '01712345678', 'is_guest' => false, 'storefront_customer_reference' => 'sf-customer-7',
        ])->assertCreated()->assertJsonPath('mobile_verified', false);

        $id = (string) $unproven->json('id');
        expect($unproven->json('registered_at'))->not->toBeNull();
        accountCall("customers/{$id}/orders", 'GET')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.verified.mobile', false);

        // A wrong code proves nothing and changes nothing.
        accountCode('mobile', '01712345678');
        accountCall('customers', body: [
            'name' => 'Ayesha Rahman', 'phone' => '01712345678', 'is_guest' => false, 'verification' => ['channel' => 'mobile', 'code' => '000000'],
        ])->assertStatus(422)->assertJsonPath('error.code', 'verification_failed');
        expect(WebsiteCustomer::query()->where('mobile', '+8801712345678')->sole()->mobile_verified_at)->toBeNull();

        $this->travel(2)->minutes();
        $code = accountCode('mobile', '01712345678');
        accountCall('customers', body: [
            'name' => 'Ayesha R.', 'phone' => '+8801712345678', 'email' => 'Ayesha@Example.TEST ', 'is_guest' => false,
            'storefront_customer_reference' => 'sf-customer-7', 'verification' => ['channel' => 'mobile', 'code' => $code],
        ])->assertCreated()->assertJsonPath('id', $id)->assertJsonPath('mobile_verified', true);

        // An order placed while signed in is the account's at once, whatever number was typed.
        websiteOrderSubmit(['storefront_order_reference' => 'SF-SIGNED-IN', 'customer' => [
            'phone' => '01999-000111', 'is_guest' => false, 'storefront_customer_reference' => 'sf-customer-7',
        ]])->assertCreated();

        $customer = WebsiteCustomer::query()->where('mobile', '+8801712345678')->sole();
        expect($customer->name)->toBe('Ayesha R.')
            ->and($customer->email_normalized)->toBe('ayesha@example.test')
            ->and($customer->email_verified_at)->toBeNull();

        $orders = accountCall("customers/{$id}/orders", 'GET', query: ['limit' => 1])->assertOk();
        expect($orders->json('meta.total'))->toBe(3)
            ->and($orders->json('meta.last_page'))->toBe(3)
            ->and($orders->json('meta.verified'))->toBe(['mobile' => true, 'email' => false])
            ->and($orders->json('data.0.storefront_order_reference'))->toBe('SF-SIGNED-IN');
    });

    it('brings in orders placed with the customer\'s email under another number once the email is proven', function () {
        websiteOrderSubmit(['storefront_order_reference' => 'SF-OTHER-NUMBER', 'customer' => ['phone' => '01912-777888', 'email' => 'mina@example.test']])->assertCreated();

        $code = accountCode('mobile', '01712345678');
        $id = (string) accountCall('customers', body: [
            'name' => 'Mina', 'phone' => '01712345678', 'is_guest' => false, 'verification' => ['channel' => 'mobile', 'code' => $code],
        ])->assertCreated()->json('id');

        accountCall("customers/{$id}/orders", 'GET')->assertOk()->assertJsonCount(0, 'data');

        // An email typed but not proven brings in nothing.
        accountCall("customers/{$id}", 'PATCH', ['email' => 'MINA@example.test'])->assertOk()->assertJsonPath('email_verified', false);
        accountCall("customers/{$id}/orders", 'GET')->assertJsonCount(0, 'data');

        $code = accountCode('email', 'mina@example.test');
        accountCall("customers/{$id}", 'PATCH', ['verification' => ['channel' => 'email', 'code' => $code]])
            ->assertOk()->assertJsonPath('email_verified', true);

        accountCall("customers/{$id}/orders", 'GET')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.storefront_order_reference', 'SF-OTHER-NUMBER');

        // Changing the number or email without a code un-proves it.
        accountCall("customers/{$id}", 'PATCH', ['phone' => '01712000999', 'email' => 'other@example.test'])
            ->assertOk()->assertJsonPath('mobile_verified', false)->assertJsonPath('email_verified', false);
    });

    it('keeps accounts on two websites apart, and a proven email unique on one website only', function () {
        websiteOrderSubmit(['storefront_order_reference' => 'SF-SITE-ONE'])->assertCreated();

        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        $there = storefrontCredential($other, [CredentialScope::OrdersRead, CredentialScope::CustomersWrite]);

        $code = accountCode('mobile', '01712345678', $there);
        $id = (string) accountCall('customers', body: [
            'name' => 'Ayesha Rahman', 'phone' => '01712345678', 'email' => 'ayesha@example.test', 'is_guest' => false,
            'verification' => ['channel' => 'mobile', 'code' => $code],
        ], credential: $there)->assertCreated()->assertJsonPath('mobile_verified', true)->json('id');

        // The same number on the other shop is its own account, with none of this shop's orders.
        expect(WebsiteCustomer::query()->count())->toBe(2);
        accountCall("customers/{$id}/orders", 'GET', credential: $there)->assertOk()->assertJsonCount(0, 'data');

        // And neither shop can reach the other's customer.
        $here = WebsiteCustomer::query()->where('website_id', $this->website->id)->sole();
        accountCall("customers/{$here->public_id}/orders", 'GET', credential: $there)->assertNotFound();
        accountCall("customers/{$id}", 'PATCH', ['name' => 'X'])->assertNotFound();

        // A code from one shop proves nothing on the other.
        Notification::fake();
        $codeThere = accountCode('email', 'ayesha@example.test', $there);
        accountCall("customers/{$here->public_id}", 'PATCH', ['verification' => ['channel' => 'email', 'code' => $codeThere]])
            ->assertStatus(422)->assertJsonPath('error.code', 'verification_failed');

        // The same email proven on both shops: allowed, one account each.
        accountCall("customers/{$id}", 'PATCH', ['verification' => ['channel' => 'email', 'code' => $codeThere]], credential: $there)->assertOk();
        Notification::fake();
        $codeHere = accountCode('email', 'ayesha@example.test');
        accountCall("customers/{$here->public_id}", 'PATCH', ['verification' => ['channel' => 'email', 'code' => $codeHere]])
            ->assertOk()->assertJsonPath('email_verified', true);

        // But on one shop, a proven email belongs to one account.
        $code = accountCode('mobile', '01555000111');
        $second = (string) accountCall('customers', body: [
            'name' => 'Someone', 'phone' => '01555000111', 'email' => 'ayesha@example.test', 'is_guest' => false,
            'verification' => ['channel' => 'mobile', 'code' => $code],
        ])->assertCreated()->json('id');
        Notification::fake();
        $code = accountCode('email', 'ayesha@example.test');
        accountCall("customers/{$second}", 'PATCH', ['verification' => ['channel' => 'email', 'code' => $code]])
            ->assertStatus(409)->assertJsonPath('error.code', 'customer_email_taken');
    });

    it('shows the partner their registered customers with registration date, spending and verification, guests on a filter', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        websiteOrderSubmit(['storefront_order_reference' => 'SF-P-1'])->assertCreated();
        websiteOrderSubmit(['storefront_order_reference' => 'SF-P-2'])->assertCreated();
        websiteOrderSubmit(['storefront_order_reference' => 'SF-GUEST', 'customer' => ['phone' => '01888-123456']])->assertCreated();

        $code = accountCode('mobile', '01712345678');
        accountCall('customers', body: [
            'name' => 'Ayesha Rahman', 'phone' => '01712345678', 'is_guest' => false, 'verification' => ['channel' => 'mobile', 'code' => $code],
        ])->assertCreated();
        $customer = WebsiteCustomer::query()->where('mobile', '+8801712345678')->sole();
        $spent = websiteTestOrders()->where('website_customer_id', $customer->id)->get()->sum(fn ($order) => (float) $order->total->toDecimal());

        $owner = $this->account->owner;

        $this->actingAs($owner)->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('customers/index')
                ->where('filters.audience', 'registered')
                ->has('customers.data', 1)
                ->where('customers.data.0.id', $customer->public_id)
                ->where('customers.data.0.orders_count', 2)
                ->where('customers.data.0.total_spent.amount', number_format($spent, 2, '.', ''))
                ->whereNot('customers.data.0.registered_at', null));

        $this->actingAs($owner)->get(route('customers.index', ['audience' => 'guests']))
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 1)->where('customers.data.0.registered_at', null));

        $this->actingAs($owner)->get(route('customers.show', ['website', $customer->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('customers/show')
                ->where('customer.mobile_verified', true)
                ->where('customer.email_verified', false)
                ->where('customer.stats.total', 2)
                ->has('customer.orders', 2));

        // Another partner cannot open this customer, or see it in their list.
        $other = websiteTestAccount();
        $this->actingAs($other->owner)->get(route('customers.show', ['website', $customer->public_id]))->assertNotFound();
        $this->actingAs($other->owner)->get(route('customers.index', ['audience' => 'all']))
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 0));
    });

    it('lets partner staff whose role may follow orders open Customers, and nobody else', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        websiteOrderSubmit(['storefront_order_reference' => 'SF-STAFF-1'])->assertCreated();

        $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();
        $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

        $this->actingAs($manager)->get(route('customers.index', ['audience' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('customers/index')->has('customers.data', 1));

        $this->actingAs($staff)->get(route('customers.index'))->assertForbidden();

        // There is no Banij-wide customer list any more: customers live in each Partner's panel.
        expect(Route::has('admin.customers.index'))->toBeFalse();
    });

    it('checks a code before a password is reset, uses it up, and proves the number of the customer who holds it', function () {
        accountCall('customers', body: ['name' => 'Ayesha Rahman', 'phone' => '01712345678', 'is_guest' => false])->assertCreated();
        $customer = WebsiteCustomer::query()->where('mobile', '+8801712345678')->sole();
        expect($customer->mobile_verified_at)->toBeNull();

        $code = accountCode('mobile', '01712345678');

        accountCall('customers/verification-codes/check', body: ['channel' => 'mobile', 'to' => '01712345678', 'code' => $code === '000000' ? '111111' : '000000'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'verification_failed');

        accountCall('customers/verification-codes/check', body: ['channel' => 'mobile', 'to' => '+8801712345678', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('customer.id', $customer->public_id)
            ->assertJsonPath('customer.mobile_verified', true);

        expect($customer->refresh()->mobile_verified_at)->not->toBeNull();

        // Used up.
        accountCall('customers/verification-codes/check', body: ['channel' => 'mobile', 'to' => '01712345678', 'code' => $code])->assertStatus(422);

        // A number with no customer on this website: proven, nobody to mark.
        Notification::fake();
        $other = accountCode('mobile', '01912000999');
        accountCall('customers/verification-codes/check', body: ['channel' => 'mobile', 'to' => '01912000999', 'code' => $other])
            ->assertOk()
            ->assertJsonPath('customer', null);

        // An emailed code works the same way, for an account that has an email; it marks nothing.
        Notification::fake();
        $emailed = accountCode('email', 'Ayesha@Example.test');
        accountCall('customers/verification-codes/check', body: ['channel' => 'email', 'to' => 'ayesha@example.test', 'code' => $emailed])
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('customer', null);
        accountCall('customers/verification-codes/check', body: ['channel' => 'email', 'to' => 'ayesha@example.test', 'code' => $emailed])->assertStatus(422);

        // A code sent by one shop proves nothing on another.
        $otherSite = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        $there = storefrontCredential($otherSite, [CredentialScope::OrdersRead, CredentialScope::CustomersWrite]);
        Notification::fake();
        $code = accountCode('mobile', '01712345678');
        accountCall('customers/verification-codes/check', body: ['channel' => 'mobile', 'to' => '01712345678', 'code' => $code], credential: $there)->assertStatus(422);
    });
});

describe('the website\'s customers (contract §6.2)', function () {
    it('keys a customer on the website and the normalised number, and keeps one per number', function () {
        $call = fn (array $body) => storefrontCall($this->credential, $this->secret, 'customers', method: 'POST', body: (string) json_encode($body), overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
        ]);

        $first = $call(['name' => 'Ayesha Rahman', 'phone' => '+8801712345678'])->assertCreated();
        $second = $call(['name' => 'Someone Else', 'phone' => '01712 345678'])->assertCreated();

        expect($second->json('id'))->toBe($first->json('id'))
            ->and(WebsiteCustomer::query()->count())->toBe(1)
            // Knowing the number does not rewrite who they are.
            ->and(WebsiteCustomer::query()->sole()->name)->toBe('Ayesha Rahman');

        $call(['name' => 'Nobody', 'phone' => 'not-a-number'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_mobile_number');
    });

    it('is another customer on another website, and answers nothing about one', function () {
        storefrontCall($this->credential, $this->secret, 'customers', method: 'POST', body: (string) json_encode([
            'name' => 'Ayesha Rahman', 'phone' => '+8801712345678',
        ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])->assertCreated();

        $other = Website::factory()->forAccount($this->account)->active()->create();
        [$credential, $secret] = storefrontCredential($other, [CredentialScope::CustomersWrite]);

        storefrontCall($credential, $secret, 'customers', method: 'POST', body: (string) json_encode([
            'name' => 'Ayesha Rahman', 'phone' => '+8801712345678',
        ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])->assertCreated();

        expect(WebsiteCustomer::query()->count())->toBe(2);

        // There is no endpoint that reads a customer back at all: a mobile
        // number is never a way into somebody's history (contract §6.2).
        storefrontCall($credential, $secret, 'customers/'.WebsiteCustomer::query()->first()?->public_id)
            ->assertMethodNotAllowed();
    });

    it('changes a customer only through the identifier the storefront was given', function () {
        websiteOrderSubmit()->assertCreated();
        $customer = WebsiteCustomer::query()->sole();

        storefrontCall($this->credential, $this->secret, 'customers/'.$customer->public_id, method: 'PATCH', body: (string) json_encode([
            'name' => 'Ayesha R.', 'email' => null,
        ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])
            ->assertOk()
            ->assertJsonPath('id', $customer->public_id);

        expect($customer->refresh()->name)->toBe('Ayesha R.')
            ->and($customer->email)->toBeNull();

        $other = Website::factory()->forAccount($this->account)->active()->create();
        [$credential, $secret] = storefrontCredential($other, [CredentialScope::CustomersWrite]);

        storefrontCall($credential, $secret, 'customers/'.$customer->public_id, method: 'PATCH', body: (string) json_encode(['name' => 'Taken']), overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
        ])->assertNotFound();

        expect($customer->refresh()->name)->toBe('Ayesha R.');
    });

    it('does not keep an order snapshot in step with a later customer edit', function () {
        websiteOrderSubmit()->assertCreated();
        $order = websiteTestOrders()->sole();
        $customer = WebsiteCustomer::query()->sole();

        storefrontCall($this->credential, $this->secret, 'customers/'.$customer->public_id, method: 'PATCH', body: (string) json_encode([
            'name' => 'Changed Later',
        ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])->assertOk();

        expect($order->refresh()->customer['name'])->toBe('Ayesha Rahman');
    });
});

/**
 * Ask for a checkout quote over the signed API.
 *
 * @param  array<string, mixed>  $body
 * @param  array{0: mixed, 1: string}|null  $credential
 */
function websiteOrderQuote(array $body = [], ?array $credential = null): TestResponse
{
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, 'checkout/quote', method: 'POST', body: (string) json_encode([
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2]],
        'payment_method' => 'online',
        // A complete quote needs where the order goes (D37).
        'delivery' => ['area_id' => deliveryTestAreaId()],
        ...$body,
    ]), overrides: ['headers' => ['Content-Type' => 'application/json']]);
}

/**
 * The parts of an order body a quote fixes: each line's price and the totals.
 *
 * @return array<string, mixed>
 */
function websiteOrderFromQuote(TestResponse $quote): array
{
    $money = fn (array $value) => ['amount' => $value['amount'], 'currency' => $value['currency']];
    $data = $quote->json('data');

    return [
        'items' => array_map(fn (array $line) => [
            'sku' => $line['sku'],
            'quantity' => $line['quantity'],
            'unit_price' => $money($line['unit_price']),
        ], $data['items']),
        'totals' => [
            'subtotal' => $money($data['subtotal']),
            'discount' => $money($data['discount']),
            'shipping' => $money($data['shipping']),
            'tax' => $money($data['tax']),
            'grand_total' => $money($data['grand_total']),
        ],
    ];
}

describe('the checkout quote (P2 H1–H3)', function () {
    it('quotes exactly what order placement then accepts', function () {
        $quote = websiteOrderQuote()->assertOk();

        $quote->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.currency', 'BDT')
            ->assertJsonPath('data.items.0.unit_price.amount', '2600.00')
            ->assertJsonPath('data.items.0.line_total.amount', '5200.00')
            ->assertJsonPath('data.subtotal.amount', '5200.00')
            ->assertJsonPath('data.shipping.amount', '60.00')
            ->assertJsonPath('data.tax.amount', '0.00')
            ->assertJsonPath('data.grand_total.amount', '5260.00')
            ->assertJsonPath('data.grand_total.minor_units', 526000)
            ->assertJsonPath('data.delivery.basis', 'area')
            ->assertJsonPath('data.delivery.area.code', 'outside_dhaka')
            ->assertJsonPath('data.items.0.availability.reservable', true)
            // Cash on delivery is on unless the shop switches it off (426824e5).
            ->assertJsonPath('data.payment.methods', ['online', 'cod']);

        $body = websiteOrderBody(websiteOrderFromQuote($quote));

        websiteOrderSubmit(body: $body)->assertCreated();
    });

    it('writes nothing and holds no stock', function () {
        $before = [
            'orders' => websiteTestOrders()->count(),
            'payments' => Payment::query()->count(),
            'reservations' => StockReservation::query()->count(),
            'ledger' => LedgerEntry::query()->count(),
            'customers' => WebsiteCustomer::query()->count(),
            'available' => $this->stock->refresh()->available,
        ];

        websiteOrderQuote()->assertOk();
        websiteOrderQuote()->assertOk();

        expect([
            'orders' => websiteTestOrders()->count(),
            'payments' => Payment::query()->count(),
            'reservations' => StockReservation::query()->count(),
            'ledger' => LedgerEntry::query()->count(),
            'customers' => WebsiteCustomer::query()->count(),
            'available' => $this->stock->refresh()->available,
        ])->toBe($before);
    });

    it('is advisory: a price changed after the quote is refused at placement with the right figures', function () {
        $quote = websiteOrderQuote()->assertOk();

        $this->selection->forceFill(['price' => Money::fromDecimal('2700.00', Currency::BDT)])->save();

        websiteOrderSubmit(body: websiteOrderBody(websiteOrderFromQuote($quote)))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'price_mismatch')
            ->assertJsonPath('error.details.authoritative.grand_total.amount', '5460.00');

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('is advisory across a flash deal: a window that closes after the quote is refused at placement', function () {
        $this->selection->forceFill([
            'promotional_price' => Money::fromDecimal('2200.00', Currency::BDT),
            'promotion_ends_at' => now()->addMinutes(5),
        ])->save();

        $quote = websiteOrderQuote()->assertOk()
            ->assertJsonPath('data.items.0.unit_price.amount', '2200.00')
            ->assertJsonPath('data.grand_total.amount', '4460.00');

        $this->travel(6)->minutes();

        websiteOrderSubmit(body: websiteOrderBody(websiteOrderFromQuote($quote)))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'price_mismatch')
            ->assertJsonPath('error.details.authoritative.grand_total.amount', '5260.00');

        expect(websiteTestOrders()->count())->toBe(0);
    });

    it('says when the stock is gone, and placement refuses the same cart', function () {
        $quote = websiteOrderQuote()->assertOk();

        app(PartnerStock::class)->move($this->stock->refresh(), StockBucket::Available, null, 19, PartnerStockMovementType::Adjustment);

        websiteOrderQuote()->assertOk()->assertJsonPath('data.items.0.availability.reservable', false);

        websiteOrderSubmit(body: websiteOrderBody(websiteOrderFromQuote($quote)))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'insufficient_stock');
    });

    it('never counts another partner\'s units as the shop\'s own', function () {
        app(PartnerStock::class)->move($this->stock->refresh(), StockBucket::Available, null, 19, PartnerStockMovementType::Adjustment);
        websiteTestOwns(websiteTestAccount(), $this->selection->product, 500);

        $quote = websiteOrderQuote()->assertOk()
            ->assertJsonPath('data.items.0.availability.quantity', 1)
            ->assertJsonPath('data.items.0.availability.reservable', false);

        websiteOrderSubmit(body: websiteOrderBody(websiteOrderFromQuote($quote)))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'insufficient_stock');
    });

    it('lets every shop reserve from central stock, as placement does', function (AccountType $type) {
        app(PartnerStock::class)->move($this->stock->refresh(), StockBucket::Available, null, 19, PartnerStockMovementType::Adjustment);
        $this->website->businessAccount->forceFill(['account_type' => $type])->save();
        $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
        StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->selection->product_id, 'available' => 500]);

        websiteOrderQuote()->assertOk()
            ->assertJsonPath('data.items.0.availability.in_stock', true)
            ->assertJsonPath('data.items.0.availability.reservable', true);
    })->with([AccountType::Conditional, AccountType::NonConditional]);

    it('answers cash on delivery the way placement does', function () {
        $this->website->forceFill(['payment_config' => ['cod' => ['enabled' => false]]])->save();

        websiteOrderQuote(['payment_method' => 'cod'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'payment_method_unavailable');

        $this->website->forceFill(['payment_config' => ['cod' => ['enabled' => true, 'maximum_amount' => '5000.00']]])->save();

        $quote = websiteOrderQuote(['payment_method' => 'cod'])->assertOk()
            ->assertJsonPath('data.payment.cod.enabled', true)
            ->assertJsonPath('data.payment.cod.eligible', false)
            ->assertJsonPath('data.payment.cod.maximum.amount', '5000.00');

        websiteOrderSubmit(body: websiteOrderBody([...websiteOrderFromQuote($quote), 'payment' => ['method' => 'cod']]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'cod_limit_exceeded');
    });

    it('refuses what placement refuses', function (Closure $arrange, array $body, int $status, string $code) {
        $arrange($this);

        websiteOrderQuote($body)->assertStatus($status)->assertJsonPath('error.code', $code);
    })->with([
        'a coupon the shop does not have' => [fn () => null, ['coupon_code' => 'EID10'], 422, 'coupon_not_applicable'],
        'a website not taking orders' => [fn ($test) => $test->website->forceFill(['status' => WebsiteStatus::Maintenance])->save(), [], 409, 'website_not_accepting_orders'],
        'an unknown product' => [fn () => null, ['items' => [['sku' => 'NO-SUCH-SKU', 'quantity' => 1]]], 422, 'product_unavailable'],
        'too many of one product' => [fn ($test) => $test->selection->product->forceFill(['max_order_quantity' => 1])->save(), [], 422, 'quantity_not_allowed'],
        'the same product twice' => [fn () => null, ['items' => [['sku' => 'A1', 'quantity' => 1], ['sku' => 'a1', 'quantity' => 1]]], 422, 'validation_failed'],
        'no payment method' => [fn () => null, ['payment_method' => ''], 422, 'validation_failed'],
    ]);

    it('never prices another website\'s product', function () {
        $other = Website::factory()->forAccount(websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']))->active()->create();
        $theirs = websiteOrderSelection($other, 100000);

        websiteOrderQuote(['items' => [['sku' => $theirs->product->sku, 'quantity' => 1]]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'product_unavailable');
    });

    it('needs the checkout scope', function () {
        $credential = storefrontCredential($this->website, [CredentialScope::CatalogRead]);

        websiteOrderQuote(credential: $credential)->assertForbidden();
    });
});

describe('delivery areas (P2 H4)', function () {
    beforeEach(function () {
        $this->division = BdLocation::create(['type' => BdLocationType::Division, 'source_id' => '3', 'name_en' => 'Dhaka', 'name_bn' => 'ঢাকা', 'is_active' => true]);
        $this->district = BdLocation::create(['type' => BdLocationType::District, 'source_id' => '26', 'source_parent_id' => '3', 'parent_id' => $this->division->id, 'name_en' => 'Dhaka', 'name_bn' => 'ঢাকা', 'is_active' => true]);
        BdLocation::create(['type' => BdLocationType::District, 'source_id' => '27', 'source_parent_id' => '3', 'parent_id' => $this->division->id, 'name_en' => 'Gazipur', 'name_bn' => 'গাজীপুর', 'is_active' => false]);
    });

    it('walks the directory by stable identifiers, never database ids', function () {
        $credential = storefrontCredential($this->website, [CredentialScope::CatalogRead]);

        $divisions = storefrontCall($credential[0], $credential[1], 'delivery/areas')->assertOk();

        $divisions->assertJsonPath('data.0.id', 'division:-:3')
            ->assertJsonPath('data.0.type', 'division')
            ->assertJsonPath('data.0.name.bn', 'ঢাকা')
            ->assertJsonPath('data.0.has_children', true);

        expect($divisions->getContent())->not->toContain('"id":'.$this->division->id.',');

        storefrontCall($credential[0], $credential[1], 'delivery/areas', ['parent' => 'division:-:3'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'district:3:26')
            ->assertJsonPath('data.0.has_children', false);

        storefrontCall($credential[0], $credential[1], 'delivery/areas', ['parent' => 'district:9:999'])->assertNotFound();
        storefrontCall($credential[0], $credential[1], 'delivery/areas', ['parent' => 'nonsense'])->assertNotFound();
    });

    it('accepts a known area on a quote and an order, and refuses an unknown one', function () {
        // Staff put Dhaka district in the Inside Dhaka zone (D46).
        AddressDistrict::query()->create(['district_id' => $this->district->id, 'name_en' => 'Dhaka', 'zone' => DeliveryArea::InsideDhaka]);
        deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '60.00');

        websiteOrderQuote(['delivery' => ['area_id' => 'district:3:26']])->assertOk()
            ->assertJsonPath('data.delivery.area_id', 'district:3:26')
            ->assertJsonPath('data.delivery.area.code', 'inside_dhaka')
            ->assertJsonPath('data.shipping.amount', '60.00');

        websiteOrderQuote(['delivery' => ['area_id' => 'district:3:27']])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        websiteOrderSubmit(['shipping_address' => ['area_id' => 'district:3:26']])->assertCreated();

        expect(websiteTestOrders()->sole()->shipping_address['area_id'] ?? null)->toBe('district:3:26');

        websiteOrderSubmit(['storefront_order_reference' => 'SF-2', 'shipping_address' => ['area_id' => 'nowhere']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    });
});

describe('delivery zones and areas (D46)', function () {
    beforeEach(function () {
        deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
        deliveryTestRate(FeeType::CustomerDeliverySubDhaka, '100.00');
        $this->geo = deliveryTestDhakaGeography();

        $area = fn (string $code, string $name, array $more = []) => AddressArea::query()->create([
            'area_key' => "area:26:{$code}", 'district_id' => $this->geo['dhaka']->id, 'name_en' => $name, ...$more,
        ]);
        $this->dhanmondi = $area('dhanmondi', 'Dhanmondi', ['upazila_id' => $this->geo['dhaka_north']->id]);
        $this->savar = $area('savar', 'Savar', ['name_bn' => 'সাভার', 'zone' => 'sub_dhaka']);
        $area('closed', 'Closed', ['is_active' => false]);

        $this->read = fn (string $path, array $query = []) => storefrontCall(...[...storefrontCredential($this->website, [CredentialScope::CatalogRead]), $path, $query]);
        $this->perKg = fn (string $zone, string $amount) => app(SetDeliveryWeightSettings::class)->handle(User::factory()->create(), 1000, 0, [
            ...array_fill_keys(array_column(DeliveryArea::cases(), 'value'), Money::zero(Currency::BDT)),
            $zone => Money::fromDecimal($amount),
        ]);
    });

    it('gives the storefront the zones, the districts and a district\'s areas', function () {
        ($this->perKg)('sub_dhaka', '20.00');

        $zones = ($this->read)('delivery/zones')->assertOk()
            ->assertJsonPath('data.zones.0.code', 'inside_dhaka')
            ->assertJsonPath('data.zones.1.name.en', 'Sub-Dhaka')
            ->assertJsonPath('data.zones.1.charge.amount', '100.00')
            ->assertJsonPath('data.zones.1.extra_per_kg.amount', '20.00')
            ->assertJsonPath('data.zones.0.extra_per_kg', null)
            ->assertJsonPath('data.included_grams', 1000);

        expect($zones->headers->get('Cache-Control'))->toContain('max-age=3600');

        // The version is the same until something changes.
        expect(($this->read)('delivery/zones')->json('data.version'))->toBe($zones->json('data.version'));
        app(ManageDeliveryCharges::class)->set(User::factory()->create(), FeeType::CustomerDeliverySubDhaka, Money::fromDecimal('110.00'));
        expect(($this->read)('delivery/zones')->json('data.version'))->not->toBe($zones->json('data.version'));

        ($this->read)('delivery/districts')->assertOk()
            ->assertJsonPath('data.0.id', 'district:30:26')
            ->assertJsonPath('data.0.zone', 'inside_dhaka');

        ($this->read)('delivery/district-areas', ['district' => 'district:30:26'])->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 'area:26:dhanmondi')
            ->assertJsonPath('data.0.replaces', 'upazila:26:493')
            ->assertJsonPath('data.1.zone', 'sub_dhaka')
            ->assertJsonPath('data.1.name.bn', 'সাভার');

        ($this->read)('delivery/district-areas', ['district' => 'district:9:999'])->assertNotFound();
        ($this->read)('delivery/district-areas')->assertStatus(422);
    });

    it('prices and places an order by its area, and keeps how the charge was made up for good', function () {
        ($this->perKg)('sub_dhaka', '20.00');
        $this->selection->product->forceFill(['shipping_weight_grams' => 1300])->save();

        // Two kettles of 1.3 kg: 2.6 kg, 1 kg covered, 2 kg started past it.
        websiteOrderQuote(['delivery' => ['area_id' => 'area:26:savar']])->assertOk()
            ->assertJsonPath('data.delivery.area.code', 'sub_dhaka')
            ->assertJsonPath('data.delivery.base.amount', '100.00')
            ->assertJsonPath('data.delivery.weight.extra_kg', 2)
            ->assertJsonPath('data.delivery.weight.charge.amount', '40.00')
            ->assertJsonPath('data.shipping.amount', '140.00');

        // A cheaper figure from the storefront is refused; the real one is taken.
        websiteOrderSubmit(storefrontDeliveryBody('area:26:savar', '100.00'))->assertUnprocessable();
        websiteOrderSubmit(storefrontDeliveryBody('area:26:savar', '140.00'))->assertCreated();

        $order = websiteTestOrders()->sole();

        expect($order->delivery_area)->toBe(DeliveryArea::SubDhaka)
            ->and($order->shipping_address['area_id'])->toBe('area:26:savar')
            ->and($order->delivery_breakdown)->toMatchArray(['zone' => 'sub_dhaka', 'base' => '100.00', 'weight_grams' => 2600, 'extra_kg' => 2, 'weight_charge' => '40.00']);

        // Moving the area or changing the charge never reaches it.
        $this->savar->forceFill(['zone' => DeliveryArea::OutsideDhaka])->save();
        app(ManageDeliveryCharges::class)->set(User::factory()->create(), FeeType::CustomerDeliverySubDhaka, Money::fromDecimal('500.00'));

        expect($order->refresh()->delivery->toDecimal())->toBe('140.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::SubDhaka)
            ->and(fn () => DB::transaction(fn () => DB::table('orders')->where('id', $order->id)->update(['delivery_breakdown' => '{}'])))->toThrow(QueryException::class);
    });

    it('still takes the older ids, in the zone of the area that stands for them', function () {
        $this->dhanmondi->forceFill(['zone' => DeliveryArea::SubDhaka])->save();

        websiteOrderQuote(['delivery' => ['area_id' => 'upazila:26:493']])->assertOk()
            ->assertJsonPath('data.delivery.area.code', 'sub_dhaka')
            ->assertJsonPath('data.shipping.amount', '100.00');
        websiteOrderQuote(['delivery' => ['area_id' => 'district:30:26']])->assertOk()->assertJsonPath('data.delivery.area.code', 'inside_dhaka');
    });

    it('refuses an area that is unknown or switched off', function (string $id) {
        websiteOrderQuote(['delivery' => ['area_id' => $id]])->assertStatus(422);
        websiteOrderSubmit(['shipping_address' => ['area_id' => $id]])->assertStatus(422);
    })->with(['area:26:nowhere', 'area:26:closed', 'area:', 'area:26:']);
});

describe('a Conditional account with an empty wallet', function () {
    it('still takes an order the shopper pays online to Banij, which receives the whole amount', function () {
        expect($this->account->isNonConditional())->toBeFalse();

        websiteOrderSubmit()->assertCreated();
    });

    it('refuses a cash-on-delivery order its wallet cannot cover, in neutral words', function () {
        app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

        websiteOrderSubmit(['payment' => ['method' => 'cod']])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'website_not_accepting_orders')
            ->assertJsonMissingPath('error.details.available');
    });
});
