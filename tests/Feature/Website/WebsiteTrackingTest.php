<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Models\OrderTrackingContext;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\Actions\AttemptTrackingDelivery;
use App\Domain\Website\Tracking\Actions\TrackOrderLifecycle;
use App\Domain\Website\Tracking\CustomerData;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Marketing and conversion tracking for partner storefronts: settings with
 * encrypted secrets, the public config storefronts get, browser events relayed
 * for Meta and TikTok, order conversions (one purchase per order), delivery
 * with retries, Google Ads offline conversions, and strict per-shop isolation.
 */

const META_TOKEN = 'EAAtesttokenvalue1234567890abcdefghijklmnopqrstuv';
const TIKTOK_TOKEN = 'tiktoktesttoken1234567890abcdef';
const GA4_SECRET = 'ga4secretvalue123';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'mitufashion.com']);
    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead, CredentialScope::OrdersWrite]);
});

/** Every platform accepts, unless a test says otherwise first. */
function trackingFakeOk(array $first = []): void
{
    Http::fake(array_merge([
        'graph.facebook.com/*' => Http::response(['events_received' => 1, 'id' => '1234567890123', 'name' => 'Pixel']),
        'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK']),
        'www.google-analytics.com/*' => Http::response('', 204),
    ], $first));
}

function trackingConnect(Website $website, TrackingPlatform $platform, array $settings = [], array $credentials = []): WebsiteTrackingIntegration
{
    $defaults = match ($platform) {
        TrackingPlatform::Google => [['ga4_measurement_id' => 'G-ABC123XYZ', 'gtm_container_id' => 'GTM-ABC1234'], ['ga4_api_secret' => GA4_SECRET, 'offline_feed_key' => str_repeat('k', 40)]],
        TrackingPlatform::Meta => [['pixel_id' => '1234567890123'], ['capi_access_token' => META_TOKEN]],
        TrackingPlatform::TikTok => [['pixel_id' => 'C9TESTPIXEL1234'], ['events_api_access_token' => TIKTOK_TOKEN]],
    };

    return WebsiteTrackingIntegration::query()->create([
        'website_id' => $website->id,
        'platform' => $platform,
        'is_enabled' => true,
        'settings' => [...$defaults[0], ...$settings],
        'credentials' => [...$defaults[1], ...$credentials],
    ]);
}

function websiteTrackingOrder(Website $website, array $attributes = []): Order
{
    $buyer = WebsiteCustomer::query()->firstOrCreate(['website_id' => $website->id, 'mobile' => '+8801712345678'], ['name' => 'Ayesha Rahman']);

    return Order::factory()->create([
        'business_account_id' => $website->business_account_id,
        'source' => OrderSource::Website,
        'website_id' => $website->id,
        'website_customer_id' => $buyer->id,
        'placed_by' => null,
        'cart_id' => null,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'status' => OrderStatus::CustomerVerificationPending,
        'customer' => ['name' => 'Ayesha Rahman', 'mobile' => '+8801712345678', 'email' => 'Ayesha@Example.com'],
        'subtotal' => Money::fromDecimal('2500.00'),
        'delivery' => Money::fromDecimal('60.00'),
        'total' => Money::fromDecimal('2560.00'),
        ...$attributes,
    ]);
}

function trackingRelay(array $events, array $context = [], ?array $credential = null): TestResponse
{
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, 'tracking/events', method: 'POST', body: (string) json_encode([
        'events' => $events,
        'context' => [
            'page_url' => 'https://mitufashion.com/product/silk',
            'client' => ['ip' => '103.4.5.6', 'user_agent' => 'Mozilla/5.0 Test', 'fbp' => 'fb.1.1700000000000.123', 'ttp' => 'ttp-cookie'],
            ...$context,
        ],
    ]), overrides: ['headers' => ['Content-Type' => 'application/json']]);
}

describe('settings', function () {
    it('keeps a token encrypted, never hands it to the page, and keeps it when the box is left empty', function () {
        trackingFakeOk();
        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.update', [$this->website->public_id, 'meta']), [
                'is_enabled' => true,
                'pixel_id' => '1234567890123',
                'capi_access_token' => META_TOKEN,
            ])
            ->assertRedirect()->assertSessionHasNoErrors();

        $raw = (string) DB::table('website_tracking_integrations')->value('credentials');
        expect($raw)->not->toContain(META_TOKEN)
            ->and(WebsiteTrackingIntegration::query()->sole()->secret('capi_access_token'))->toBe(META_TOKEN);

        // Saved again without the token: still there.
        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.update', [$this->website->public_id, 'meta']), ['is_enabled' => true, 'pixel_id' => '1234567890123'])
            ->assertSessionHasNoErrors();
        expect(WebsiteTrackingIntegration::query()->sole()->secret('capi_access_token'))->toBe(META_TOKEN);

        $page = $this->actingAs($this->account->owner)->get(route('websites.marketing.index', $this->website->public_id))->assertOk();
        expect($page->getContent())->not->toContain(META_TOKEN);
        $page->assertInertia(fn (Assert $p) => $p->component('websites/marketing')
            ->where('platforms.1.secrets_set.capi_access_token', true)
            ->where('platforms.1.settings.pixel_id', '1234567890123'));

        expect(json_encode(AuditLog::query()->where('action', 'website.tracking_saved')->get()->toArray()))->not->toContain(META_TOKEN);
    });

    it('saves the conversion choices and records who changed them', function () {
        trackingFakeOk();

        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.options', $this->website->public_id), ['cod_purchase_trigger' => 'delivered', 'consent_mode' => 'ask', 'report_milestones' => true])
            ->assertRedirect()->assertSessionHasNoErrors();

        expect($this->website->refresh()->tracking_options)->toMatchArray(['cod_purchase_trigger' => 'delivered', 'consent_mode' => 'ask', 'report_milestones' => true])
            ->and(AuditLog::query()->where('action', 'website.tracking_options_saved')->exists())->toBeTrue();

        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.options', $this->website->public_id), ['cod_purchase_trigger' => 'whenever', 'consent_mode' => 'granted'])
            ->assertSessionHasErrors('cod_purchase_trigger');
    });

    it('refuses an id in the wrong shape, and switching on without an id', function () {
        trackingFakeOk();
        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.update', [$this->website->public_id, 'google']), ['is_enabled' => false, 'ga4_measurement_id' => 'UA-12345'])
            ->assertSessionHasErrors('ga4_measurement_id');

        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.update', [$this->website->public_id, 'meta']), ['is_enabled' => true])
            ->assertSessionHasErrors('is_enabled');
    });

    it('shows one partner nothing of another partner\'s tracking', function () {
        trackingFakeOk();
        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        trackingConnect($other, TrackingPlatform::Meta);

        $this->actingAs($this->account->owner)->get(route('websites.marketing.index', $other->public_id))->assertNotFound();
        $this->actingAs($this->account->owner)
            ->put(route('websites.marketing.update', [$other->public_id, 'meta']), ['is_enabled' => false])
            ->assertNotFound();
    });

    it('hands the storefront ids and switches, never a secret', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Google);
        trackingConnect($this->website, TrackingPlatform::Meta, ['domain_verification' => 'abcdefghij12345']);
        WebsiteTrackingIntegration::query()->create(['website_id' => $this->website->id, 'platform' => TrackingPlatform::TikTok, 'is_enabled' => false, 'settings' => ['pixel_id' => 'C9OFFPIXEL1234']]);

        $response = storefrontCall($this->credential, $this->secret, 'site')->assertOk();

        expect($response->getContent())->not->toContain(META_TOKEN)->not->toContain(GA4_SECRET)->not->toContain(str_repeat('k', 40))
            ->and($response->json('data.tracking.google.ga4_measurement_id'))->toBe('G-ABC123XYZ')
            ->and($response->json('data.tracking.google.server_events'))->toBeTrue()
            ->and($response->json('data.tracking.meta.pixel_id'))->toBe('1234567890123')
            ->and($response->json('data.tracking.meta.domain_verification'))->toBe('abcdefghij12345')
            ->and($response->json('data.tracking.tiktok'))->toBeNull()
            ->and($response->json('data.tracking.cod_purchase_trigger'))->toBe('confirmed');
    });
});

describe('browser events relayed for server-side tracking', function () {
    it('sends them to Meta and TikTok with the browser\'s event id, and not to Google', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Google);
        trackingConnect($this->website, TrackingPlatform::Meta);
        trackingConnect($this->website, TrackingPlatform::TikTok);

        trackingRelay([[
            'event' => 'add_to_cart', 'event_id' => 'atc.abc123', 'currency' => 'BDT', 'value' => 2490,
            'items' => [['id' => 'FW-1-M', 'name' => 'Cotton Panjabi', 'price' => 2490, 'quantity' => 1]],
            'user' => ['em' => hash('sha256', 'ayesha@example.com')],
        ]])->assertStatus(202)->assertJsonPath('queued', 2);

        expect(TrackedEvent::query()->pluck('platform')->map->value->sort()->values()->all())->toBe(['meta', 'tiktok'])
            ->and(TrackedEvent::query()->pluck('status')->unique()->all())->toBe([TrackedEvent::SENT]);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com/v27.0/1234567890123/events')
            && $request['access_token'] === META_TOKEN
            && $request['data'][0]['event_name'] === 'AddToCart'
            && $request['data'][0]['event_id'] === 'atc.abc123'
            && $request['data'][0]['action_source'] === 'website'
            && $request['data'][0]['user_data']['em'] === [hash('sha256', 'ayesha@example.com')]
            && $request['data'][0]['user_data']['client_user_agent'] === 'Mozilla/5.0 Test'
            && $request['data'][0]['custom_data']['contents'][0]['id'] === 'FW-1-M');

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'business-api.tiktok.com')
            && $request->header('Access-Token') === [TIKTOK_TOKEN]
            && $request['event_source_id'] === 'C9TESTPIXEL1234'
            && $request['data'][0]['event'] === 'AddToCart'
            && $request['data'][0]['event_id'] === 'atc.abc123');

        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'google-analytics.com'));

        // The stored payload never holds a token.
        expect(json_encode(TrackedEvent::query()->pluck('payload')))->not->toContain(META_TOKEN)->not->toContain(TIKTOK_TOKEN);
    });

    it('takes the same event id once, and never a purchase from a browser', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta);

        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.1', 'items' => [['id' => 'A1']]]]);
        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.1', 'items' => [['id' => 'A1']]]]);
        trackingRelay([['event' => 'purchase', 'event_id' => 'purchase.SF-1', 'value' => 9999]]);

        expect(TrackedEvent::query()->count())->toBe(1)
            ->and(TrackedEvent::query()->sole()->duplicates)->toBe(1);
    });

    it('sends nothing to Meta or TikTok when the visitor denied advertising consent', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta);

        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.2']], ['consent' => ['ad_user_data' => 'denied', 'ad_storage' => 'denied']]);

        expect(TrackedEvent::query()->count())->toBe(0);
    });

    it('cannot send an event to another shop\'s pixel', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta);
        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        $otherIntegration = trackingConnect($other, TrackingPlatform::Meta, ['pixel_id' => '9999999999999']);

        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.3']], [], storefrontCredential($other, [CredentialScope::CatalogRead]));

        expect(TrackedEvent::query()->sole()->integration_id)->toBe($otherIntegration->id);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '1234567890123'));
    });
});

describe('order conversions', function () {
    it('counts a cash-on-delivery order as one purchase when confirmed, by default', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Google);
        trackingConnect($this->website, TrackingPlatform::Meta);
        $order = websiteTrackingOrder($this->website);
        OrderTrackingContext::query()->create([
            'website_id' => $this->website->id, 'storefront_order_reference' => $order->storefront_order_reference, 'order_id' => $order->id,
            'context' => ['client' => ['ga_client_id' => '123.456', 'ga_session_id' => '1700000000', 'user_agent' => 'Mozilla/5.0 Test', 'gclid' => 'Cj0KCQtestgclid'], 'page_url' => 'https://mitufashion.com/checkout'],
        ]);

        app(TrackOrderLifecycle::class)->placed($order);
        expect(TrackedEvent::query()->where('event', 'purchase')->count())->toBe(0);

        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Confirmed);
        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Confirmed);

        $purchases = TrackedEvent::query()->where('event', 'purchase')->get();
        expect($purchases)->toHaveCount(2) // one per platform
            ->and($purchases->pluck('event_id')->unique()->all())->toBe(['purchase.'.$order->storefront_order_reference])
            ->and($purchases->sum('duplicates'))->toBe(2);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'google-analytics.com/mp/collect')
            && str_contains($request->url(), 'api_secret='.GA4_SECRET)
            && $request['client_id'] === '123.456'
            && $request['events'][0]['name'] === 'purchase'
            && $request['events'][0]['params']['transaction_id'] === $order->storefront_order_reference
            && (float) $request['events'][0]['params']['value'] === 2500.0
            && (float) $request['events'][0]['params']['shipping'] === 60.0
            && $request['events'][0]['params']['session_id'] === '1700000000'
            && $request['user_data']['sha256_phone_number'] === [hash('sha256', '+8801712345678')]);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['data'][0]['event_name'] === 'Purchase'
            && $request['data'][0]['user_data']['ph'] === [hash('sha256', '8801712345678')]
            && $request['data'][0]['user_data']['em'] === [hash('sha256', 'ayesha@example.com')]
            && $request['data'][0]['custom_data']['order_id'] === $order->storefront_order_reference);
    });

    it('counts an online order when it is paid, and a delivered-trigger shop only at delivery', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta);
        $online = websiteTrackingOrder($this->website, ['status' => OrderStatus::PaymentPending]);
        $online->payment->forceFill(['gateway' => 'sslcommerz'])->save();

        app(TrackOrderLifecycle::class)->moved($online->refresh(), OrderStatus::Paid);
        expect(TrackedEvent::query()->where('order_id', $online->id)->where('event', 'purchase')->count())->toBe(1);

        $this->website->forceFill(['tracking_options' => ['cod_purchase_trigger' => 'delivered']])->save();
        $cod = websiteTrackingOrder($this->website);

        app(TrackOrderLifecycle::class)->moved($cod, OrderStatus::Confirmed);
        app(TrackOrderLifecycle::class)->moved($cod, OrderStatus::Shipped);
        expect(TrackedEvent::query()->where('order_id', $cod->id)->where('event', 'purchase')->count())->toBe(0);

        app(TrackOrderLifecycle::class)->moved($cod, OrderStatus::Delivered);
        expect(TrackedEvent::query()->where('order_id', $cod->id)->pluck('event')->all())
            ->toEqualCanonicalizing(['order_confirmed', 'order_dispatched', 'order_delivered', 'purchase']);
    });

    it('takes the revenue back with a refund when a purchased order is cancelled, once', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Google);
        $order = websiteTrackingOrder($this->website);

        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Confirmed);
        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Cancelled);
        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Refunded);

        expect(TrackedEvent::query()->where('event', 'refund')->count())->toBe(1);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'mp/collect') && $request['events'][0]['name'] === 'refund');
    });

    it('reports fulfilment steps to Google Analytics only when asked', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Google);
        $order = websiteTrackingOrder($this->website);

        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Packing);
        expect(TrackedEvent::query()->count())->toBe(0);

        $this->website->forceFill(['tracking_options' => ['report_milestones' => true]])->save();
        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Packing);
        expect(TrackedEvent::query()->sole()->event)->toBe('order_progress');
    });
});

describe('delivery', function () {
    it('tries a busy platform again later, and fails a refusal at once', function () {
        trackingFakeOk([
            'graph.facebook.com/*' => Http::sequence()->push(['error' => ['message' => 'Busy']], 503)->push(['events_received' => 1]),
            'business-api.tiktok.com/*' => Http::response(['code' => 40001, 'message' => 'Invalid access token']),
        ]);
        trackingConnect($this->website, TrackingPlatform::Meta);
        $tiktok = trackingConnect($this->website, TrackingPlatform::TikTok);

        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.9']]);

        $meta = TrackedEvent::query()->where('platform', 'meta')->sole();
        expect($meta->status)->toBe(TrackedEvent::PENDING)
            ->and($meta->attempts)->toBe(1)
            ->and($meta->next_attempt_at)->not->toBeNull();

        expect(TrackedEvent::query()->where('platform', 'tiktok')->sole()->status)->toBe(TrackedEvent::FAILED)
            ->and($tiktok->refresh()->status)->toBe(WebsiteTrackingIntegration::FAILING)
            ->and($tiktok->last_error)->toContain('Invalid access token');

        app(AttemptTrackingDelivery::class)->handle($meta->id);
        expect($meta->refresh()->status)->toBe(TrackedEvent::SENT);
    });

    it('lets the partner retry failed events', function () {
        trackingFakeOk(['business-api.tiktok.com/*' => Http::sequence()->push(['code' => 40001, 'message' => 'Bad'])->push(['code' => 0])]);
        trackingConnect($this->website, TrackingPlatform::TikTok);
        trackingRelay([['event' => 'view_item', 'event_id' => 'vi.10']]);
        expect(TrackedEvent::query()->sole()->status)->toBe(TrackedEvent::FAILED);

        $this->actingAs($this->account->owner)
            ->post(route('websites.marketing.retry', [$this->website->public_id, 'tiktok']))
            ->assertRedirect();

        expect(TrackedEvent::query()->sole()->status)->toBe(TrackedEvent::SENT);
    });

    it('checks a connection and sends a test event marked with the test code', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta, ['test_event_code' => 'TEST1234']);

        $this->actingAs($this->account->owner)->post(route('websites.marketing.test', [$this->website->public_id, 'meta']), ['kind' => 'connection'])->assertRedirect();
        $this->actingAs($this->account->owner)->post(route('websites.marketing.test', [$this->website->public_id, 'meta']), ['kind' => 'event'])->assertRedirect();

        expect(WebsiteTrackingIntegration::query()->sole()->status)->toBe(WebsiteTrackingIntegration::CONNECTED)
            ->and(TrackedEvent::query()->sole()->is_test)->toBeTrue();
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && ($request['test_event_code'] ?? null) === 'TEST1234');
    });

    it('never puts a secret in an error message', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 7 for https://www.google-analytics.com/mp/collect?measurement_id=G-ABC123XYZ&api_secret='.GA4_SECRET));
        trackingConnect($this->website, TrackingPlatform::Google);

        app(TrackOrderLifecycle::class)->moved(websiteTrackingOrder($this->website), OrderStatus::Confirmed);

        expect((string) TrackedEvent::query()->where('event', 'purchase')->value('last_error'))->toContain('[redacted]')->not->toContain(GA4_SECRET);
    });
});

describe('Google Ads offline conversions and monitoring', function () {
    it('lists purchased orders from Google Ads clicks, with the website\'s key only', function () {
        trackingFakeOk();
        $google = trackingConnect($this->website, TrackingPlatform::Google);
        $order = websiteTrackingOrder($this->website);
        OrderTrackingContext::query()->create([
            'website_id' => $this->website->id, 'storefront_order_reference' => $order->storefront_order_reference, 'order_id' => $order->id,
            'context' => ['client' => ['gclid' => 'Cj0KCQtestgclid123']],
        ]);
        app(TrackOrderLifecycle::class)->moved($order, OrderStatus::Confirmed);

        $this->get(route('tracking.google-ads-offline', ['website' => $this->website->public_id, 'key' => 'wrong']))->assertNotFound();

        $csv = $this->get(route('tracking.google-ads-offline', ['website' => $this->website->public_id, 'key' => $google->secret('offline_feed_key')]))
            ->assertOk()->getContent();

        expect($csv)->toStartWith("Parameters:TimeZone=Asia/Dhaka\nGoogle Click ID,Conversion Name")
            ->toContain('Cj0KCQtestgclid123,"Banij purchase",')
            ->toContain(',2500.00,BDT,"'.$order->storefront_order_reference.'",Granted,Granted');
    });

    it('opens the monitor to staff who manage integrations, not to partners', function () {
        trackingFakeOk();
        trackingConnect($this->website, TrackingPlatform::Meta);

        $this->actingAs($this->account->owner)->get(route('admin.marketing-tracking.index'))->assertForbidden();
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.marketing-tracking.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/marketing-tracking')->where('integrations.data.0.platform', 'meta'));
    });

    it('hashes customer data the way the platforms ask', function () {
        trackingFakeOk();
        expect(CustomerData::phone('01712-345678'))->toBe('8801712345678')
            ->and(CustomerData::googleEmail('Mitu.Rahman@Gmail.com'))->toBe('miturahman@gmail.com')
            ->and(CustomerData::hashed('A@B.com', '01712345678')['ph_e164'])->toBe(hash('sha256', '+8801712345678'))
            ->and(CustomerData::hash(hash('sha256', 'x')))->toBe(hash('sha256', 'x'));
    });
});
