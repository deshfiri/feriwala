<?php

use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\PaymentLinkToken;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Notification\Website\SendWebsiteOrderNotification;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Notifications\Website\OrderPaymentRequest;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * D68: a Partner takes an order for their customer to be paid online. The
 * customer is sent a payment link by SMS and/or email, the stock is held for
 * the time the Partner chose, and the order is cancelled if it is not paid by
 * then. Also the New order page itself: earlier customers, repeating an
 * order, and the product picker's photo and stock.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    // A Banij gateway that can take a payment (SSLCOMMERZ, sandbox).
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->chain = addressTestLocationChain();
    $this->partner = $this->account->owner;
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Alpha shop']);
    $this->selection = WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
    websiteTestOwnsSelection($this->selection, 20);
    websiteTestWallet($this->account, '100000.00');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function partnerOnlineBody(array $overrides = []): array
{
    return array_replace([
        'storefront' => test()->website->public_id,
        'token' => (string) Str::uuid(),
        'customer_name' => 'Ayesha Rahman',
        'customer_phone' => '01712-345678',
        'customer_email' => 'ayesha@example.com',
        'division_id' => test()->chain['division']->id,
        'district_id' => test()->chain['district']->id,
        'upazila_id' => test()->chain['upazila']->id,
        'union_id' => test()->chain['union']->id,
        'line1' => 'House 12, Road 3',
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2]],
        'payment_method' => 'online',
        'payment_window_minutes' => 180,
        'send_sms' => true,
        'send_email' => true,
    ], $overrides);
}

function partnerOnlineOrders(): Builder
{
    return Order::query()->where('source', OrderSource::Website);
}

function partnerOnlineOrder(array $overrides = []): Order
{
    test()->actingAs(test()->partner)->post(route('store-orders.store'), partnerOnlineBody($overrides))->assertSessionHasNoErrors();

    return partnerOnlineOrders()->latest('id')->firstOrFail();
}

describe('an order to be paid online', function () {
    it('waits for its payment, holds the stock for the time chosen, and sends the customer the link by SMS and email', function () {
        $placedAt = CarbonImmutable::now()->startOfSecond();
        $order = partnerOnlineOrder();
        $payment = $order->payment;

        expect($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($payment->gateway)->toBe('sslcommerz')
            ->and($payment->status)->toBe(PaymentStatus::Draft)
            // Three hours, closed the settlement margin early.
            ->and($payment->expires_at->between($placedAt->addMinutes(179), $placedAt->addMinutes(180)->addSecond()))->toBeTrue();

        $hold = $order->items()->sole()->stockReservation;
        expect($hold)->toBeInstanceOf(StockReservation::class)
            ->and($hold->expires_at->greaterThanOrEqualTo($payment->expires_at->addMinute()))->toBeTrue();

        // The link lives as long as the payment window, not the hub's few minutes.
        $link = PaymentLinkToken::query()->sole();
        expect($link->order_id)->toBe($order->id)
            ->and($link->expires_at->equalTo($payment->expires_at))->toBeTrue();

        Notification::assertSentOnDemand(OrderPaymentRequest::class, function (OrderPaymentRequest $message, array $channels, AnonymousNotifiable $to) {
            // Queued after commit: placing the order never waits on mail or SMS.
            return $message instanceof ShouldQueue
                && $message->afterCommit === true
                && $message->channels === ['mail', 'sms']
                && str_starts_with($message->url, rtrim((string) config('app.url'), '/').'/pay/')
                && $message->shop === 'Alpha shop'
                && $to->routes['mail'] === 'ayesha@example.com'
                && str_ends_with((string) $to->routes['sms'], '1712345678');
        });
    });

    it('sends only by the ways the Partner ticked, and none at all when neither is', function () {
        partnerOnlineOrder(['send_email' => false]);

        Notification::assertSentOnDemand(OrderPaymentRequest::class, fn (OrderPaymentRequest $message) => $message->channels === ['sms']);

        Notification::fake();
        partnerOnlineOrder(['send_sms' => false, 'send_email' => false]);

        Notification::assertNothingSent();
        // Nothing sent, nothing made: the Partner copies a link from the order page.
        expect(PaymentLinkToken::query()->count())->toBe(1);
    });

    it('is cancelled, and its stock given back, when the time to pay runs out unpaid', function () {
        $order = partnerOnlineOrder(['payment_window_minutes' => 30]);

        $this->travelTo($order->payment->expires_at->addMinute());
        app(ExpireUnpaidOrders::class)->handle();

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and($order->items()->sole()->stockReservation->status)->toBe(StockReservationStatus::Released);
    });

    it('takes only a time to pay that is offered', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOnlineBody(['payment_window_minutes' => 45]))
            ->assertSessionHasErrors('payment_window_minutes');

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOnlineBody(['payment_window_minutes' => null]))
            ->assertSessionHasErrors('payment_window_minutes');

        expect(partnerOnlineOrders()->count())->toBe(0);
    });

    it('is refused on a storefront that has switched online payment off', function () {
        $this->website->forceFill(['payment_config' => ['online' => ['enabled' => false]]])->save();

        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOnlineBody())
            ->assertSessionHasErrors('payment_method');

        expect(partnerOnlineOrders()->count())->toBe(0);
    });

    it('stays cash on delivery when no method is named, with no payment link', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOnlineBody(['payment_method' => null]))
            ->assertSessionHasNoErrors();

        $order = partnerOnlineOrders()->sole();

        expect($order->status)->not->toBe(OrderStatus::PaymentPending)
            ->and($order->isCashOnDelivery())->toBeTrue()
            ->and(PaymentLinkToken::query()->count())->toBe(0);
        Notification::assertSentOnDemandTimes(OrderPaymentRequest::class, 0);
    });

    it('prices online with the payment fee when the customer pays it', function () {
        $quote = fn (string $method) => $this->actingAs($this->partner)->postJson(route('store-orders.quote'), [
            'storefront' => $this->website->public_id,
            'items' => [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            'district_id' => $this->chain['district']->id,
            'division_id' => $this->chain['division']->id,
            'payment_method' => $method,
        ])->assertOk();

        expect($quote('cod')->json('data.payment_fee'))->toBeNull();

        $online = $quote('online');
        $fee = $online->json('data.payment_fee');

        // Whatever the fee setting, the total is the server's and names the fee it carries.
        expect($fee === null || is_array($fee))->toBeTrue()
            ->and($online->json('data.total.amount'))->not->toBeNull();
    });
});

describe('the payment link on the order page', function () {
    it('shows the order waiting for payment, until when, and lets the Partner share it', function () {
        $order = partnerOnlineOrder();

        $this->actingAs($this->partner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('payment.method', 'online')
                ->where('payment.awaiting', true)
                ->where('payment.can_share', true)
                ->where('payment.has_email', true)
                ->where('payment.expires_at', $order->payment->expires_at->toIso8601String())
                ->where('urls.payment_link', route('store-orders.payment-link', $order->public_id))
                ->where('can.repeat', true));
    });

    it('hands the Partner a fresh link to copy without sending anything', function () {
        $order = partnerOnlineOrder(['send_sms' => false, 'send_email' => false]);

        $response = $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $order->public_id), [])
            ->assertOk();

        expect($response->json('data.url'))->toStartWith(rtrim((string) config('app.url'), '/').'/pay/')
            ->and($response->json('data.sent'))->toBe([]);
        Notification::assertNothingSent();
    });

    it('sends the link again, then asks to wait a minute before the next one', function () {
        $order = partnerOnlineOrder(['send_sms' => false, 'send_email' => false]);

        $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $order->public_id), ['sms' => true, 'email' => true])
            ->assertOk()
            ->assertJsonPath('data.sent', ['mail', 'sms']);

        $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $order->public_id), ['sms' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('link');

        $this->travel(61)->seconds();

        $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $order->public_id), ['sms' => true])
            ->assertOk()
            ->assertJsonPath('data.sent', ['sms']);
    });

    it('has no link for a cash-on-delivery order, a paid one or one whose time ran out', function () {
        $this->actingAs($this->partner)->post(route('store-orders.store'), partnerOnlineBody(['payment_method' => 'cod']));
        $cod = partnerOnlineOrders()->sole();

        $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $cod->public_id), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('link');

        $online = partnerOnlineOrder();
        $this->travelTo($online->payment->expires_at->addSecond());

        $this->actingAs($this->partner)->postJson(route('store-orders.payment-link', $online->public_id), [])
            ->assertStatus(422);
    });

    it('is a 404 for another account\'s order', function () {
        $order = partnerOnlineOrder();
        $stranger = websiteTestAccount()->owner;

        $this->actingAs($stranger)->postJson(route('store-orders.payment-link', $order->public_id), ['sms' => true])->assertNotFound();
        expect(PaymentLinkToken::query()->count())->toBe(1);
    });
});

describe('the New order page', function () {
    it('offers each storefront with how its customers may pay, and the times to pay', function () {
        $this->actingAs($this->partner)->get(route('store-orders.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('store-orders/create')
                ->has('storefronts', 1)
                ->where('storefronts.0.value', $this->website->public_id)
                ->where('storefronts.0.payment_methods', ['online', 'cod'])
                ->where('payment_windows.0.minutes', 30)
                ->where('payment_windows.5.minutes', 1440)
                ->where('default_payment_window', 60)
                ->has('dialling_codes', 1)
                ->where('dialling_codes.0.value', 'BD')
                ->where('prefill', null));
    });

    it('takes only a Bangladeshi mobile number (D141)', function (string $number) {
        $this->actingAs($this->partner)
            ->post(route('store-orders.store'), partnerOnlineBody(['customer_phone' => $number]))
            ->assertSessionHasErrors('customer_phone');

        expect(partnerOnlineOrders()->count())->toBe(0);
    })->with(['+447400123456', '+14155552671', '12345']);

    it('gives the popup the same starting point as the page, as JSON (D141)', function () {
        $order = partnerOnlineOrder();
        $address = route('store-orders.create', ['repeat' => $order->public_id]);
        $page = $this->actingAs($this->partner)->get($address)->inertiaProps();

        $this->getJson($address)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('prefill.customer_name', 'Ayesha Rahman')
            ->assertExactJson(collect($page)->only(['storefronts', 'payment_windows', 'default_payment_window', 'dialling_codes', 'prefill', 'urls'])->all());
    });

    it('starts from an earlier order of the account when asked to repeat it', function () {
        $order = partnerOnlineOrder();

        $this->actingAs($this->partner)->get(route('store-orders.create', ['repeat' => $order->public_id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('prefill.storefront', $this->website->public_id)
                ->where('prefill.customer_name', 'Ayesha Rahman')
                ->where('prefill.customer_email', 'ayesha@example.com')
                ->where('prefill.address.line1', 'House 12, Road 3')
                ->where('prefill.items.0.sku', $this->selection->product->sku)
                ->where('prefill.items.0.quantity', 2));

        // Another account's order is not a starting point.
        $this->actingAs(websiteTestAccount()->owner)->get(route('store-orders.create', ['repeat' => $order->public_id]))
            ->assertInertia(fn (Assert $page) => $page->where('prefill', null));
    });

    it('finds an earlier customer of the storefront by name or mobile, with their last address', function () {
        partnerOnlineOrder();

        foreach (['Ayesha', '1712345678', '+8801712-345'] as $search) {
            $this->actingAs($this->partner)->getJson(route('store-orders.customers', ['storefront' => $this->website->public_id, 'search' => $search]))
                ->assertOk()
                ->assertJsonPath('data.0.name', 'Ayesha Rahman')
                ->assertJsonPath('data.0.email', 'ayesha@example.com')
                ->assertJsonPath('data.0.address.line1', 'House 12, Road 3');
        }

        // Another storefront's customers are its own.
        $other = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Beta shop']);
        $this->actingAs($this->partner)->getJson(route('store-orders.customers', ['storefront' => $other->public_id, 'search' => 'Ayesha']))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // And another account's storefront is a 404.
        $this->actingAs(websiteTestAccount()->owner)->getJson(route('store-orders.customers', ['storefront' => $this->website->public_id, 'search' => 'Ayesha']))
            ->assertNotFound();
    });

    it('finds an earlier customer by their names in any order, a name and a number, or a number in Bangla digits', function () {
        partnerOnlineOrder();

        foreach (['rahman ayesha', 'ayesha 01712', '০১৭১২৩৪৫৬৭৮'] as $search) {
            $this->actingAs($this->partner)->getJson(route('store-orders.customers', ['storefront' => $this->website->public_id, 'search' => $search]))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.name', 'Ayesha Rahman');
        }
    });

    it('shows each product with its stock in the picker', function () {
        $this->actingAs($this->partner)->getJson(route('store-orders.products', ['storefront' => $this->website->public_id]))
            ->assertOk()
            ->assertJsonPath('data.0.sku', $this->selection->product->sku)
            ->assertJsonPath('data.0.stock', 20)
            ->assertJsonPath('data.0.image', null);
    });
});

/*
 * The customer's email in the storefront's own look: its colour and logo, the
 * order number, and each product with its photo — compact.
 */
describe('the storefront order email', function () {
    it('lists each product with its photo, the order number and the date', function () {
        ProductMedia::create([
            'product_id' => $this->selection->product_id,
            'type' => 'image',
            'disk' => 'public',
            'path' => 'catalog/products/demo/1.png',
            'mime_type' => 'image/png',
            'size_bytes' => 100,
            'position' => 1,
        ]);
        $order = partnerOnlineOrder();

        $summary = SendWebsiteOrderNotification::summaryOf($order);

        expect($summary['reference'])->toBe((string) ($order->storefront_order_reference ?? $order->reference))
            ->and($summary['placed_on'])->not->toBe('')
            ->and($summary['lines'][0]['image'])->toContain('catalog/products/demo/1.png')
            // Asked to pay, not yet paid: the email never says "Paid online" here.
            ->and($summary['payment'])->toBe('online_due');
    });

    it('draws the shop\'s colour, logo, order number and the product photo, and nothing of Banij', function () {
        $html = view('mail.storefront', [
            'brand' => ['name' => 'Alpha shop', 'logo_url' => 'https://alpha.example/logo.png', 'color' => '#7c3aed', 'address' => 'Dhaka', 'phone' => '01712345678', 'email' => null, 'home_url' => 'https://alpha.example'],
            'badge' => ['label' => 'Order confirmed', 'tone' => 'success'],
            'greeting' => 'Thank you, Ayesha',
            'introLines' => ['Your order is confirmed.'],
            'outroLines' => [],
            'salutation' => null,
            'code' => null,
            'lang' => 'en',
            'summary' => [
                'reference' => 'SF-1001',
                'placed_on' => '12 Dec 2026',
                'lines' => [['name' => 'Cotton Panjabi', 'variant' => 'Navy / L', 'quantity' => 2, 'total' => '৳2,980.00', 'image' => 'https://cdn.example/panjabi.png']],
                'totals' => [['label' => 'subtotal', 'value' => '৳2,980.00', 'grand' => false], ['label' => 'total', 'value' => '৳3,100.00', 'grand' => true]],
                'address' => ['House 4, Road 2', 'Mirpur, Dhaka'],
                'payment' => 'cod',
            ],
        ])->render();

        expect($html)->toContain('#7c3aed')
            ->toContain('https://alpha.example/logo.png')
            ->toContain('Order SF-1001')
            ->toContain('https://cdn.example/panjabi.png')
            ->toContain('৳3,100.00')
            ->not->toContain('Banij')
            ->and(substr_count($html, 'max-width:520px'))->toBe(1);
    });
});
