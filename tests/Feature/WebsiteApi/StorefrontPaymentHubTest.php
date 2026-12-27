<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ConfigureGateway;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLinkToken;
use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Catalog\Models\Category;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Order\Actions\AnnounceWebsitePayment;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderStatusChange;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\WebsiteAddresses;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Banij's centralized payment hub for partner storefronts (D41).
 *
 * Provider answers are mocked (Http::fake): no sandbox or live transaction is
 * run here. What is proved is Banij's own behaviour around them.
 */
const HUB_CHECKOUT = 'https://sandbox.sslcommerz.com/gwprocess/v4/gw.php?Q=pay&SESSIONKEY=session-1';

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->gateway = new ArrayObject(['reachable' => true, 'checkout' => HUB_CHECKOUT, 'sessions' => 0]);
    $this->validation = new ArrayObject(['status' => 'VALID', 'currency_amount' => '5260.00', 'currency_type' => 'BDT']);
    $this->epsStatuses = new ArrayObject;

    Http::fake(function (ClientRequest $request) {
        // EPS, for the tests that make it the hub's default.
        if (str_contains($request->url(), '/Auth/GetToken')) {
            return Http::response(['token' => 'a.b.c']);
        }

        if (str_contains($request->url(), '/InitializeEPS')) {
            return Http::response(['TransactionId' => 'eps-session', 'RedirectURL' => 'https://pg.eps.com.bd/PG?data=eps-session']);
        }

        if (str_contains($request->url(), 'CheckMerchantTransactionStatus')) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = (string) ($query['merchantTransactionId'] ?? '');

            return Http::response(['MerchantTransactionId' => $id, 'EpsTransactionId' => 'C1', ...($this->epsStatuses[$id] ?? ['Status' => 'Pending', 'TotalAmount' => '5260.00'])]);
        }

        if (str_contains($request->url(), 'gwprocess')) {
            if (! $this->gateway['reachable']) {
                throw new ConnectionException('Connection refused');
            }

            $this->gateway['sessions']++;

            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => $this->gateway['checkout'], 'sessionkey' => 'session-1']);
        }

        return Http::response($this->validation->getArrayCopy());
    });

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    // A Conditional account takes cash on delivery only with wallet cover.
    websiteTestWallet($this->account, '100000.00');
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'shop.test']);
    // Serving, so the shop has a home to send customers back to (D125).
    WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.test']);

    [$this->credential, $this->secret] = storefrontCredential($this->website, [
        CredentialScope::OrdersWrite, CredentialScope::OrdersRead, CredentialScope::CustomersWrite, CredentialScope::CatalogRead,
    ]);

    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.test/webhooks/banij-api');

    $this->selection = hubSelection($this->website);
    websiteTestOwns(BusinessAccount::query()->findOrFail($this->selection->business_account_id), $this->selection->product, 20);
    app(PartnerStock::class)->itemFor(BusinessAccount::query()->findOrFail($this->selection->business_account_id), $this->selection->product_id, null);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->hub = app(StorefrontPaymentHub::class);
});

function hubSelection(Website $website): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct([
            'category_id' => Category::query()->where('is_active', true)->value('id')
                ?? Category::create(['name' => 'Kitchen', 'slug' => 'kitchen-'.Str::lower(Str::random(6)), 'is_active' => true])->id,
        ])->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

/** Switch the hub on, with SSLCOMMERZ as its default. */
function hubOn(): void
{
    config(['payment.storefront_hub.available' => true]);
    test()->hub->setDefault(test()->account->owner, 'sslcommerz');
    test()->hub->setEnabled(test()->account->owner, true);
}

function hubOrder(array $overrides = [], ?string $key = null, ?array $credential = null): TestResponse
{
    $money = fn (string $amount) => ['amount' => $amount, 'currency' => 'BDT'];
    $body = array_replace_recursive([
        'storefront_order_reference' => 'SF-HUB-'.Str::upper(Str::random(6)),
        'placed_at' => now()->toIso8601String(),
        'customer' => ['name' => 'Ayesha Rahman', 'phone' => '01712-345678', 'email' => 'ayesha@example.test', 'is_guest' => true],
        'shipping_address' => ['line1' => 'House 12, Road 5', 'city' => 'Dhaka', 'district' => 'Dhaka', 'postcode' => '1216', 'country' => 'BD', 'area_id' => deliveryTestAreaId()],
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2, 'unit_price' => $money('2600.00')]],
        'totals' => ['subtotal' => $money('5200.00'), 'discount' => $money('0.00'), 'shipping' => $money('60.00'), 'tax' => $money('0.00'), 'grand_total' => $money('5260.00')],
        'payment' => ['method' => 'online'],
    ], $overrides);

    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, 'orders', method: 'POST', body: (string) json_encode($body),
        overrides: ['headers' => ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Content-Type' => 'application/json']]);
}

/** The payment of the (only) website order placed in the test. */
function hubPayment(): Payment
{
    return Order::query()->where('website_id', test()->website->id)->sole()->payment;
}

/** Where the shop's customers are sent back to: its home page. */
function hubHome(): string
{
    return (string) app(WebsiteAddresses::class)->home(test()->website);
}

/** The token at the end of a Banij payment link. */
function hubToken(string $url): string
{
    $prefix = rtrim((string) config('app.url'), '/').'/pay/';
    expect($url)->toStartWith($prefix);

    return substr($url, strlen($prefix));
}

function hubIpn(string $reference): array
{
    $fields = ['tran_id' => $reference, 'val_id' => 'val-1', 'status' => 'VALID'];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    return $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ];
}

/** A signed SSLCOMMERZ post for `$reference`, claiming `$status`. */
function hubSignedPost(string $reference, string $status): array
{
    $fields = ['tran_id' => $reference, 'val_id' => 'val-1', 'status' => $status];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    return $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ];
}

/** EPS switched on with credentials, and made the hub's default. */
function hubOnWithEps(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define('payment.eps.mode', 'payment', SettingType::String, 'live');
    $settings->define('payment.eps.enabled', 'payment', SettingType::Boolean, true);

    foreach (['base_url' => 'https://pgapi.eps.com.bd', 'merchant_id' => 'M', 'store_id' => 'S', 'username' => 'u', 'password' => 'p', 'hash_key' => 'k'] as $key => $value) {
        $settings->define("payment.eps.live.{$key}", 'payment', SettingType::String, $value, isEncrypted: true);
    }

    config(['payment.storefront_hub.available' => true]);
    test()->hub->setDefault(test()->account->owner, 'eps');
    test()->hub->setEnabled(test()->account->owner, true);
}

describe('while the hub is off (the default)', function () {
    it('takes online payment exactly as before: the gateway\'s own address, opened at once, no link', function () {
        $order = hubOrder()->assertCreated();

        expect($order->json('payment.redirect_url'))->toBe(HUB_CHECKOUT)
            ->and($this->gateway['sessions'])->toBe(1)
            ->and(PaymentLinkToken::query()->count())->toBe(0)
            ->and($this->hub->enabled())->toBeFalse();
    });

    it('cannot be switched on before the deployment allows it, nor without a default that can take payments', function () {
        expect(fn () => $this->hub->setEnabled($this->account->owner, true))->toThrow(InvalidArgumentException::class);

        config(['payment.storefront_hub.available' => true]);
        expect(fn () => $this->hub->setEnabled($this->account->owner, true))->toThrow(InvalidArgumentException::class)
            // EPS has no credentials here: not a default anyone can choose.
            ->and(fn () => $this->hub->setDefault($this->account->owner, 'eps'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->hub->setDefault($this->account->owner, 'bkash'))->toThrow(InvalidArgumentException::class);
    });
});

describe('through the hub', function () {
    beforeEach(fn () => hubOn());

    it('answers the order with a Banij link and contacts no gateway until it is opened', function () {
        $response = hubOrder()->assertCreated();
        $url = (string) $response->json('payment.redirect_url');

        expect($url)->toStartWith(config('app.url').'/pay/')
            ->and($this->gateway['sessions'])->toBe(0)
            ->and($response->json('payment.status'))->toBe('draft');

        $link = PaymentLinkToken::query()->sole();
        expect($link->token_hash)->toBe(hash('sha256', hubToken($url)))
            ->and(PaymentLinkToken::query()->where('token_hash', hubToken($url))->exists())->toBeFalse();
    });

    it('offers "online" without a choice of gateway, and ignores a gateway a storefront still names', function () {
        $quote = storefrontCall($this->credential, $this->secret, 'site')->assertOk();
        expect($quote->json('data.checkout.gateways') ?? [])->toBe([]);

        $order = hubOrder(['payment' => ['gateway' => 'bkash']])->assertCreated();
        expect(Order::query()->where('public_id', $order->json('id'))->sole()->payment->gateway)->toBe('sslcommerz');
    });

    it('redirects the link straight to the gateway\'s hosted checkout, privately, with no page of its own', function () {
        $url = (string) hubOrder()->json('payment.redirect_url');

        $this->get($url)
            ->assertStatus(303)
            ->assertRedirect(HUB_CHECKOUT)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');

        $payment = hubPayment();
        expect($payment->status)->toBe(PaymentStatus::Initiated)
            ->and($payment->gateway)->toBe('sslcommerz')
            ->and(PaymentLinkToken::query()->sole()->open_count)->toBe(1);
    });

    it('reuses the checkout it opened when the link is opened again, never starting a second session', function () {
        $url = (string) hubOrder()->json('payment.redirect_url');

        $this->get($url)->assertRedirect(HUB_CHECKOUT);
        $this->get($url)->assertRedirect(HUB_CHECKOUT);
        $this->get($url)->assertRedirect(HUB_CHECKOUT);

        expect($this->gateway['sessions'])->toBe(1)
            ->and(Payment::query()->whereKey(hubPayment()->id)->count())->toBe(1)
            ->and(PaymentLinkToken::query()->sole()->open_count)->toBe(3);
    });

    it('sends an expired link, a paid payment and an unreachable gateway back to the shop, never to an address from the request', function () {
        $url = (string) hubOrder()->json('payment.redirect_url');

        // The gateway cannot be reached: back to the shop to try again.
        $this->gateway['reachable'] = false;
        $failed = $this->get($url.'?return=https://evil.example/')->assertStatus(303)->headers->get('Location');
        expect($failed)->toStartWith(hubHome())->toContain('payment=fail')->not->toContain('evil');

        // Expired.
        PaymentLinkToken::query()->update(['expires_at' => now()->subMinute()]);
        expect($this->get($url)->headers->get('Location'))->toContain('payment=expired');
    });

    it('never redirects to a host the gateway does not serve its checkout from', function () {
        $this->gateway['checkout'] = 'https://sslcommerz.com.evil.example/pay';
        $url = (string) hubOrder()->json('payment.redirect_url');

        expect($this->get($url)->headers->get('Location'))->toStartWith(hubHome())->toContain('payment=fail');
    });

    it('refuses a token it never issued without showing anything else', function () {
        $this->get('/pay/'.str_repeat('A', 43))->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    });

    it('settles the payment only on the gateway\'s verified answer, tells the shop payment.confirmed, and returns the customer', function () {
        $placed = hubOrder()->assertCreated();
        $url = (string) $placed->json('payment.redirect_url');
        $order = Order::query()->where('public_id', $placed->json('id'))->sole();

        $this->get($url)->assertRedirect(HUB_CHECKOUT);

        // The browser coming back says nothing by itself.
        $this->get(route('website-orders.payment.return', $order->public_id))->assertStatus(303);
        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending);

        $this->post(route('webhooks.payment', 'sslcommerz'), hubIpn((string) $order->payment->reference))->assertOk();

        $order->refresh();
        expect($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($order->status)->not->toBe(OrderStatus::PaymentPending);

        $delivery = WebhookDelivery::query()->where('event_type', 'payment.confirmed')->sole();
        expect($delivery->payload['data'])->toMatchArray([
            'order_id' => $order->public_id,
            'payment_id' => $order->payment->public_id,
            'payment_method' => 'online',
            'payment_status' => 'paid',
            'gateway' => 'sslcommerz',
            'amount' => '5260.00',
            'currency' => 'BDT',
        ])->and($delivery->payload['data']['order'])->toBe([
            'id' => $order->public_id,
            'reference' => $order->reference,
            'storefront_order_reference' => $order->storefront_order_reference,
        ]);

        // The order's own move is told beside it.
        expect(WebhookDelivery::query()->where('event_type', 'order.status_changed')->count())->toBeGreaterThanOrEqual(1);

        // A repeated notification is no second confirmation.
        $this->post(route('webhooks.payment', 'sslcommerz'), hubIpn((string) $order->payment->reference))->assertOk();
        expect(WebhookDelivery::query()->where('event_type', 'payment.confirmed')->count())->toBe(1);

        // The link of a paid order sends the customer back to the shop, never to pay again.
        $sessions = $this->gateway['sessions'];
        expect($this->get($url)->headers->get('Location'))->toStartWith(hubHome())->toContain('payment=return')
            ->and($this->gateway['sessions'])->toBe($sessions);
    });

    it('keeps a payment already handed to a gateway on that gateway, and offers no online payment when the default cannot take one', function () {
        $url = (string) hubOrder()->json('payment.redirect_url');
        $this->get($url)->assertRedirect(HUB_CHECKOUT);

        // The default moves to a gateway that cannot take payments here.
        app(SettingsRepository::class)->set(StorefrontPaymentHub::DEFAULT_GATEWAY, 'eps');

        // The attempt in flight keeps its gateway.
        $this->get($url)->assertRedirect(HUB_CHECKOUT);
        expect(hubPayment()->gateway)->toBe('sslcommerz');

        // New orders: no online payment, and no silent failover.
        $site = storefrontCall($this->credential, $this->secret, 'site')->assertOk();
        expect($site->json('data.checkout.payment_methods'))->not->toContain('online');
        hubOrder()->assertStatus(422)->assertJsonPath('error.code', 'payment_method_unavailable');
    });

    it('cannot switch off the gateway the running hub depends on', function () {
        expect(fn () => app(ConfigureGateway::class)->setEnabled($this->account->owner, 'sslcommerz', false))
            ->toThrow(RuntimeException::class, __('payment_hub.refused.default_in_use'));
    });

    it('lets a shop switch online payment off, leaving cash on delivery', function () {
        $this->website->forceFill(['payment_config' => ['online' => ['enabled' => false]]])->save();

        $site = storefrontCall($this->credential, $this->secret, 'site')->assertOk();
        expect($site->json('data.checkout.payment_methods'))->toBe(['cod']);
        hubOrder()->assertStatus(422)->assertJsonPath('error.code', 'payment_method_unavailable');
        hubOrder(['payment' => ['method' => 'cod']])->assertCreated();
        expect(PaymentLinkToken::query()->count())->toBe(0);
    });

    it('opens the payment again through a fresh link from payment-session, with its id, status and lifetime', function () {
        $id = (string) hubOrder()->json('id');

        $session = storefrontCall($this->credential, $this->secret, "orders/{$id}/payment-session", method: 'POST', body: '{}',
            overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])->assertOk();

        expect($session->json('redirect_url'))->toStartWith(config('app.url').'/pay/')
            ->and($session->json('payment_url'))->toBe($session->json('redirect_url'))
            ->and($session->json('payment_id'))->toBe(hubPayment()->public_id)
            ->and($session->json('payment_status'))->toBe('draft')
            ->and($session->json('expires_in'))->toBeGreaterThan(0)->toBeLessThanOrEqual(900)
            ->and(PaymentLinkToken::query()->count())->toBe(2);
    });

    it('answers a payment\'s status to its own website only', function () {
        hubOrder()->assertCreated();
        $payment = hubPayment();

        storefrontCall($this->credential, $this->secret, 'payments/'.$payment->public_id)->assertOk()
            ->assertJsonPath('data.payment_id', $payment->public_id)
            ->assertJsonPath('data.payment_status', 'draft')
            ->assertJsonPath('data.order_status', 'payment_pending')
            ->assertJsonPath('data.amount.amount', '5260.00');

        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        [$otherCredential, $otherSecret] = storefrontCredential($other, [CredentialScope::OrdersRead]);
        storefrontCall($otherCredential, $otherSecret, 'payments/'.$payment->public_id)->assertNotFound();
    });
});

describe('administration', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('shows staff the hub with its gateways and lets them choose the default and switch it on, audited', function () {
        config(['payment.storefront_hub.available' => true]);

        $this->actingAs($this->staff)->get(route('admin.gateways.switches'))
            ->assertInertia(fn ($page) => $page
                ->where('storefront_hub.available', true)
                ->where('storefront_hub.enabled', false)
                ->where('storefront_hub.gateways.0.name', 'sslcommerz')
                ->where('storefront_hub.gateways.0.ready', true));

        $this->actingAs($this->staff)
            ->put(route('admin.gateways.storefront-hub.update'), ['default_gateway' => 'sslcommerz', 'enabled' => '1'])
            ->assertSessionHasNoErrors();

        expect($this->hub->enabled())->toBeTrue()
            ->and($this->hub->defaultGateway())->toBe('sslcommerz')
            ->and(DB::table('audit_logs')->whereIn('action', ['payment_hub.default_changed', 'payment_hub.enabled'])->count())->toBe(2);
    });

    it('refuses a default that cannot take payments, and switching on where the deployment does not allow it', function () {
        $this->actingAs($this->staff)
            ->put(route('admin.gateways.storefront-hub.update'), ['default_gateway' => 'sslcommerz', 'enabled' => '1'])
            ->assertSessionHasErrors('payment_hub');

        config(['payment.storefront_hub.available' => true]);
        $this->actingAs($this->staff)
            ->put(route('admin.gateways.storefront-hub.update'), ['default_gateway' => 'eps', 'enabled' => '0'])
            ->assertSessionHasErrors('payment_hub');

        // The default may be prepared ahead of approval; EPS (no credentials) never replaced it, and the hub stayed off.
        expect($this->hub->enabled())->toBeFalse()->and($this->hub->chosenDefault())->toBe('sslcommerz');
    });

    it('keeps the hub settings away from a partner', function () {
        $this->actingAs($this->account->owner)
            ->put(route('admin.gateways.storefront-hub.update'), ['default_gateway' => 'sslcommerz', 'enabled' => '1'])
            ->assertForbidden();
    });

    it('lets the partner, or staff for them, switch their shop\'s online payment off and on', function () {
        $this->actingAs($this->account->owner)
            ->put(route('websites.settings.online-payment.update', $this->website->public_id), ['enabled' => '0'])
            ->assertRedirect(route('websites.settings.edit', $this->website->public_id));

        expect($this->hub->onlineEnabledFor($this->website->refresh()))->toBeFalse()
            ->and(app(WebsiteCheckoutRules::class)->paymentMethods($this->website, Currency::BDT))->toBe(['cod']);

        $this->actingAs($this->staff)
            ->put(route('admin.websites.settings.online-payment.update', $this->website->public_id), ['enabled' => '1'])
            ->assertRedirect();

        expect($this->hub->onlineEnabledFor($this->website->refresh()))->toBeTrue();

        $this->actingAs($this->account->owner)->get(route('websites.settings.edit', $this->website->public_id))
            ->assertInertia(fn ($page) => $page->where('online_payment.enabled', true)->where('online_payment.available', true));
    });
});

it('will not run the hub in production on a Banij address that is not https', function () {
    config(['payment.storefront_hub.available' => true, 'app.url' => 'http://banij.example']);
    $this->hub->setDefault($this->account->owner, 'sslcommerz');
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => $this->hub->setEnabled($this->account->owner, true))
        ->toThrow(InvalidArgumentException::class, __('payment_hub.refused.not_https'));

    app()->detectEnvironment(fn () => 'testing');
});

it('records why the customer cancelled, when the shop asked, and ignores a reason it does not know', function () {
    $cancel = fn (string $id, array $body) => storefrontCall($this->credential, $this->secret, "orders/{$id}/cancellation", method: 'POST', body: (string) json_encode($body),
        overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']]);

    $first = (string) hubOrder()->json('id');
    $cancel($first, ['reason' => 'found_better_price'])->assertOk()->assertJsonPath('status', 'cancelled');

    $change = OrderStatusChange::query()
        ->where('order_id', Order::query()->where('public_id', $first)->value('id'))
        ->where('new_status', OrderStatus::Cancelled->value)
        ->sole();
    expect($change->internal_note)->toBe('The customer found a better price elsewhere.');

    // An older storefront, or a code from nowhere: cancelled just the same.
    $second = (string) hubOrder()->json('id');
    $cancel($second, ['reason' => 'because'])->assertOk()->assertJsonPath('status', 'cancelled');
});

describe('the payment spec, checked', function () {
    it('opens one gateway session for a payment however many of its links are opened', function () {
        hubOn();
        $placed = hubOrder()->assertCreated();
        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);

        $id = (string) $placed->json('id');
        $again = storefrontCall($this->credential, $this->secret, "orders/{$id}/payment-session", method: 'POST', body: '{}',
            overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])->assertOk();

        // A second link, a moment later: the checkout already open, not a new session.
        $this->get((string) $again->json('redirect_url'))->assertRedirect(HUB_CHECKOUT);

        expect($this->gateway['sessions'])->toBe(1);
    });

    it('keeps the order open to pay again when the gateway declines an attempt, and says so', function () {
        hubOn();
        $placed = hubOrder()->assertCreated();
        $order = Order::query()->where('public_id', $placed->json('id'))->sole();
        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);

        $this->validation['status'] = 'FAILED';

        $landing = $this->post(route('website-orders.payment.failed', $order->public_id), hubSignedPost((string) $order->payment->reference, 'FAILED'))
            ->assertStatus(303)
            ->headers->get('Location');

        expect($landing)->toContain('payment=fail')
            ->and($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated);
    });

    // Found 2026-12-27: its first time to pay over, an attempt that failed ended an order staff had on hold.
    it('keeps an order on hold open to pay again too, however late the attempt is declined', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        hubOn();
        $placed = hubOrder()->assertCreated();
        $order = Order::query()->where('public_id', $placed->json('id'))->sole();
        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);
        $staff = testPlatformStaff(PlatformRole::OrderManager);
        app(HoldOrder::class)->handle($order, $staff, 'Checking the address with them.');
        $this->travel(1)->hour();

        $this->validation['status'] = 'FAILED';
        $this->post(route('website-orders.payment.failed', $order->public_id), hubSignedPost((string) $order->payment->reference, 'FAILED'))->assertStatus(303);

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated);

        app(ReleaseOrderHold::class)->handle($order, $staff);
        app(ExpireUnpaidOrders::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated);
    });

    it('sends a payment the gateway confirmed back as paid, whichever return address the browser used', function () {
        hubOn();
        $placed = hubOrder()->assertCreated();
        $order = Order::query()->where('public_id', $placed->json('id'))->sole();
        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);

        $landing = $this->post(route('website-orders.payment.failed', $order->public_id), hubSignedPost((string) $order->payment->reference, 'VALID'))
            ->headers->get('Location');

        expect($landing)->toContain('payment=return')
            ->and($order->refresh()->payment->status)->toBe(PaymentStatus::Paid);
    });

    it('never tells a shop a cash-on-delivery payment is an online one', function () {
        $placed = hubOrder(['payment' => ['method' => 'cod']])->assertCreated();
        $payment = Order::query()->where('public_id', $placed->json('id'))->sole()->payment;

        $payment->transitionTo(PaymentStatus::Cancelled)->save();
        app(AnnounceWebsitePayment::class)->handle($payment);

        expect(WebhookDelivery::query()->where('event_type', 'like', 'payment.%')->count())->toBe(0);
    });

    it('refuses an EPS order without the customer\'s full address, rather than borrowing the Partner\'s', function () {
        hubOnWithEps();

        hubOrder(['shipping_address' => ['postcode' => null]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'payer_address_incomplete')
            ->assertJsonPath('error.details.missing', ['postcode']);

        expect(Order::query()->where('website_id', $this->website->id)->count())->toBe(0);
    });

    it('sends EPS the customer\'s own name, mobile, email and address', function () {
        hubOnWithEps();
        $placed = hubOrder()->assertCreated();

        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect('https://pg.eps.com.bd/PG?data=eps-session');

        $sent = Http::recorded(fn (ClientRequest $request) => str_contains($request->url(), '/InitializeEPS'))->sole()[0];
        $sent = json_decode($sent->body(), true);

        expect($sent['customerName'] ?? null)->toBe('Ayesha Rahman')
            ->and($sent['customerEmail'] ?? null)->toBe('ayesha@example.test')
            ->and($sent['CustomerAddress'] ?? null)->toBe('House 12, Road 5')
            ->and($sent['CustomerPostcode'] ?? null)->toBe('1216')
            ->and($sent['CustomerPhone'] ?? null)->toBe('01712345678')
            ->and(hubPayment()->payer_address_snapshot['postcode'])->toBe('1216');
    });

    it('takes a storefront payment end to end through EPS: link, hosted page, verified return, confirmed', function () {
        hubOnWithEps();
        $placed = hubOrder()->assertCreated();
        $order = Order::query()->where('public_id', $placed->json('id'))->sole();

        $this->get((string) $placed->json('payment.redirect_url'))->assertRedirect('https://pg.eps.com.bd/PG?data=eps-session');

        $attempt = (string) $order->payment->refresh()->gateway_reference;
        $this->epsStatuses[$attempt] = ['Status' => 'Success', 'TotalAmount' => '5260.00'];

        $landing = $this->get(route('website-orders.payment.return', ['order' => $order->public_id, 'MerchantTransactionId' => $attempt, 'Status' => 'Success']))
            ->assertStatus(303)
            ->headers->get('Location');

        expect($landing)->toContain('payment=return')
            ->and($order->refresh()->payment->status)->toBe(PaymentStatus::Paid)
            ->and($order->payment->gateway)->toBe('eps')
            ->and(WebhookDelivery::query()->where('event_type', 'payment.confirmed')->sole()->payload['data']['gateway'])->toBe('eps');
    });

    it('runs with both gateways on: a new default takes new payments, and a payment in flight keeps its own', function () {
        hubOn();
        $first = hubOrder()->assertCreated();
        $this->get((string) $first->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);

        // EPS configured beside SSLCOMMERZ, and made the default.
        hubOnWithEps();
        $second = hubOrder()->assertCreated();
        $this->get((string) $second->json('payment.redirect_url'))->assertRedirect('https://pg.eps.com.bd/PG?data=eps-session');

        $gateways = Order::query()->whereIn('public_id', [$first->json('id'), $second->json('id')])->get()
            ->mapWithKeys(fn (Order $order) => [$order->public_id => $order->payment->gateway]);

        expect($gateways[$first->json('id')])->toBe('sslcommerz')
            ->and($gateways[$second->json('id')])->toBe('eps');

        // The first customer opening their link again is still sent to SSLCOMMERZ.
        $this->get((string) $first->json('payment.redirect_url'))->assertRedirect(HUB_CHECKOUT);
    });
});
