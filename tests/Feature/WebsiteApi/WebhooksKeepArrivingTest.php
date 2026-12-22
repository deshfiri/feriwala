<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\Website\Actions\AttemptWebhookDelivery;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Actions\PublishWebsiteEvent;
use App\Domain\Website\Actions\RecomputeWebsiteConnectionHealth;
use App\Domain\Website\Actions\RecoverWebsiteConnections;
use App\Domain\Website\Actions\RepointWebhookEndpoint;
use App\Domain\Website\Actions\TestWebhookEndpoint;
use App\Domain\Website\Api\WebhookSender;
use App\Domain\Website\Api\WebhookSignature;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteConnectionProblem;
use App\Domain\Website\Jobs\CheckWebsiteConnection;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Domain\Website\Jobs\FollowWebsiteAddress;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\WebhookLog;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\Queries\WebsiteConnectionStatus;
use App\Integrations\Store\Support\DnsHostResolver;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/**
 * A store keeps receiving updates, whatever changes around it (D85).
 *
 * The causes found for webhooks failing one or two weeks after a store was
 * connected: a secret the store does not hold, a store that moved, a store
 * that cannot read its orders back, locks and jobs lost on the way. Each is
 * either put right by Banij itself or named at once for a person.
 */
beforeEach(function () {
    Notification::fake();

    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'shop.example.com']);
    [$this->endpoint, $this->secret] = keepArrivingEndpoint($this->website);

    // The store: which secret it holds, and what it answers otherwise.
    $this->storeSecret = $this->secret;
    $this->answer = null;
    $this->sent = [];

    Http::fake(function (HttpRequest $request) {
        $this->sent[] = $request;
        $body = $request->body();
        $timestamp = $request->header(WebhookSignature::HEADER_TIMESTAMP)[0] ?? '';
        $signature = $request->header(WebhookSignature::HEADER_SIGNATURE)[0] ?? '';

        if ($this->answer !== null) {
            return ($this->answer)($request);
        }

        return hash_equals(WebhookSignature::sign($this->storeSecret, $timestamp, $body), $signature)
            ? Http::response(['status' => 'ok'], 200)
            : Http::response(['error' => 'invalid_signature'], 401);
    });
});

/**
 * @return array{0: WebsiteWebhookEndpoint, 1: string}
 */
function keepArrivingEndpoint(Website $website, string $url = 'https://shop.example.com/webhooks/banij-api'): array
{
    $result = app(ManageWebhookEndpoint::class)->configure($website, $website->businessAccount->owner, $url);

    return [$result['endpoint'], (string) $result['secret']];
}

function keepArrivingSend(Website $website, WebhookEvent $event = WebhookEvent::WebsiteUpdated, int $subject = 1): WebhookDelivery
{
    $delivery = app(PublishWebsiteEvent::class)->handle($website, $event, ['id' => 'X'.$subject], $event->concernsAnOrder() ? 'order' : 'website', $subject);

    return $delivery->refresh();
}

describe('a store holding the previous secret', function () {
    it('is sent the update again signed with the previous secret, and keeps getting it until it takes the new one', function () {
        $old = $this->secret;
        $new = app(ManageWebhookEndpoint::class)->rotate($this->endpoint, $this->account->owner);

        // The store was never given the new secret.
        $first = keepArrivingSend($this->website);

        expect($first->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($this->sent)->toHaveCount(2)
            ->and($this->endpoint->refresh()->store_on_previous_secret_since)->not->toBeNull();

        // Next time the old one goes first: one request.
        $this->sent = [];
        expect(keepArrivingSend($this->website, subject: 2)->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($this->sent)->toHaveCount(1);

        // An hour on, the new one is tried again; the store now holds it.
        $this->travel(AttemptWebhookDelivery::TRY_CURRENT_SECRET_EVERY_MINUTES + 1)->minutes();
        $this->storeSecret = $new;
        $this->sent = [];

        expect(keepArrivingSend($this->website, subject: 3)->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($this->sent)->toHaveCount(1)
            ->and($this->endpoint->refresh()->store_on_previous_secret_since)->toBeNull()
            ->and($old)->not->toBe($new);
    });

    it('can fetch its secret over its own signed connection, and is told when none is set', function () {
        [$credential, $secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead, CredentialScope::OrdersRead]);

        storefrontCall($credential, $secret, 'webhook')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('webhook.url', 'https://shop.example.com/webhooks/banij-api')
            ->assertJsonPath('webhook.secret', $this->secret)
            ->assertJsonPath('webhook.previous_secret', null)
            ->assertJsonPath('webhook.active', true);

        // A catalogue-only key cannot learn it.
        [$catalogue, $catalogueSecret] = storefrontCredential($this->website);
        storefrontCall($catalogue, $catalogueSecret, 'webhook')->assertForbidden();

        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        [$otherCredential, $otherSecret] = storefrontCredential($other, [CredentialScope::OrdersRead]);

        storefrontCall($otherCredential, $otherSecret, 'webhook')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'webhook_not_configured');
    });
});

describe('the old secret, once it should no longer work', function () {
    it('is not used after it expires, unless the store still takes only it, and staff can retire it at once', function () {
        $new = app(ManageWebhookEndpoint::class)->rotate($this->endpoint, $this->account->owner);

        // Past the grace, for a store never seen on the old one: not used.
        $this->travel(2)->days();
        $this->sent = [];
        expect(keepArrivingSend($this->website)->state)->toBe(WebhookDeliveryState::Retrying)
            ->and($this->sent)->toHaveCount(1);

        // A new rotation starts over; within its grace the old one is tried.
        $this->storeSecret = $new;
        app(ManageWebhookEndpoint::class)->rotate($this->endpoint->refresh(), $this->account->owner);
        expect(keepArrivingSend($this->website, subject: 2)->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($this->endpoint->refresh()->store_on_previous_secret_since)->not->toBeNull();

        // A leak: retired at once, and the store no longer gets updates signed with it.
        app(ManageWebhookEndpoint::class)->retirePrevious($this->endpoint, $this->account->owner);
        $this->sent = [];
        expect(keepArrivingSend($this->website, subject: 3)->state)->toBe(WebhookDeliveryState::Retrying)
            ->and($this->sent)->toHaveCount(1)
            ->and($this->endpoint->refresh()->previous_secret)->toBeNull();
    });
});

describe('what is wrong, named at once', function () {
    it('treats a host\'s own limits and a store briefly down behind a proxy as passing', function () {
        foreach ([429 => 'Too Many Requests', 508 => 'Resource Limit Is Reached', 522 => 'cloudflare: Connection timed out'] as $status => $page) {
            $this->answer = fn () => Http::response($page, $status);
            keepArrivingSend($this->website, subject: $status);

            expect(WebsiteConnectionProblem::from($this->website->refresh()->connection_problem)->needsAPerson())->toBeFalse();
        }
    });

    it('lets a passing problem not hide one only a person can put right, and clears both when the webhook is switched off', function () {
        $this->storeSecret = 'other';
        keepArrivingSend($this->website);
        $since = $this->website->refresh()->connection_problem_since;

        $this->travel(5)->minutes();
        $this->answer = fn () => Http::response('', 500);
        keepArrivingSend($this->website, subject: 2);

        expect($this->website->refresh()->connection_problem)->toBe('secret_mismatch')
            ->and($this->website->connection_problem_since->equalTo($since))->toBeTrue();

        storefrontCredential($this->website);
        app(ManageWebhookEndpoint::class)->disable($this->endpoint, $this->account->owner);

        expect($this->website->refresh()->connection_problem)->toBeNull()
            ->and(app(WebsiteConnectionStatus::class)->of($this->website)['state'])->toBe('no_webhook');
    });

    it('names a secret the store does not hold, and clears it when an update lands', function () {
        $this->storeSecret = 'not-what-banij-signs-with';
        $this->website->forceFill(['last_api_seen_at' => now()])->save();

        $delivery = keepArrivingSend($this->website);
        $website = $this->website->refresh();

        expect($delivery->state)->toBe(WebhookDeliveryState::Retrying)
            ->and($website->connection_problem)->toBe('secret_mismatch')
            // Shown at once, not after half an hour of retries.
            ->and($website->connection_health)->toBe(WebsiteConnectionHealth::Degraded)
            ->and(app(WebsiteConnectionStatus::class)->of($website))->toMatchArray(['state' => 'secret_mismatch', 'status' => 'action_required']);

        $this->storeSecret = $this->secret;
        keepArrivingSend($this->website, subject: 2);

        expect($this->website->refresh()->connection_problem)->toBeNull();
    });

    it('keeps a store that cannot read its orders named until an order update lands', function () {
        $this->answer = fn (HttpRequest $request) => str_contains($request->body(), 'order.status_changed')
            ? Http::response(['error' => 'try_again'], 503)
            : Http::response(['status' => 'ok'], 200);

        keepArrivingSend($this->website, WebhookEvent::OrderStatusChanged);
        expect($this->website->refresh()->connection_problem)->toBe('store_read_back');

        // A catalogue update landing says nothing about orders.
        keepArrivingSend($this->website, WebhookEvent::WebsiteUpdated, 2);
        expect($this->website->refresh()->connection_problem)->toBe('store_read_back');

        $this->answer = null;
        keepArrivingSend($this->website, WebhookEvent::OrderStatusChanged, 3);
        expect($this->website->refresh()->connection_problem)->toBeNull();
    });

    it('judges order updates apart, so a landed catalogue update does not hide given-up ones', function () {
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        $order = keepArrivingSend($this->website, WebhookEvent::OrderStatusChanged);
        $order->forceFill(['state' => WebhookDeliveryState::Failed, 'next_retry_at' => null])->save();
        SyncQueueFailure::create([
            'website_id' => $this->website->id, 'kind' => 'webhook_delivery', 'webhook_delivery_id' => $order->id,
            'error' => 'The storefront answered 503.', 'attempts' => 9, 'failed_at' => now(),
        ]);
        $this->website->forceFill(['connection_problem' => null])->save();

        $this->travel(1)->minutes();
        keepArrivingSend($this->website, WebhookEvent::WebsiteUpdated, 2);

        expect(app(RecomputeWebsiteConnectionHealth::class)->handle($this->website->id))->toBe(WebsiteConnectionHealth::Degraded);
    });
});

describe('a store that moved', function () {
    it('is followed to an address of the same website once a test there is acknowledged, and the move is logged', function () {
        $this->answer = fn (HttpRequest $request) => str_contains($request->url(), 'https://www.shop.example.com/')
            ? Http::response(['status' => 'ok'], 200)
            : Http::response('', 301, ['Location' => 'https://www.shop.example.com/webhooks/banij-api']);

        $delivery = keepArrivingSend($this->website);
        $log = WebhookLog::query()->where('webhook_delivery_id', $delivery->id)->firstOrFail();

        expect($log->response_location)->toBe('https://www.shop.example.com/webhooks/banij-api')
            ->and($delivery->last_error)->toContain('moved to https://www.shop.example.com/webhooks/banij-api')
            ->and($this->endpoint->refresh()->url)->toBe('https://www.shop.example.com/webhooks/banij-api')
            ->and($delivery->next_retry_at->lessThanOrEqualTo(now()))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'website.webhook_repointed')->exists())->toBeTrue();
    });

    it('is never followed to another website\'s address, or where no storefront acknowledges', function () {
        // Elsewhere would acknowledge: it must not even be asked.
        $this->answer = fn (HttpRequest $request) => str_contains($request->url(), 'elsewhere.example.net')
            ? Http::response(['status' => 'ok'], 200)
            : Http::response('', 301, ['Location' => 'https://elsewhere.example.net/webhooks/banij-api']);
        keepArrivingSend($this->website);

        expect(collect($this->sent)->contains(fn (HttpRequest $request) => str_contains($request->url(), 'elsewhere.example.net')))->toBeFalse()
            ->and($this->endpoint->refresh()->url)->toBe('https://shop.example.com/webhooks/banij-api')
            ->and($this->website->refresh()->connection_problem)->toBe('moved')
            ->and($this->website->connection_problem_detail)->toBe('https://elsewhere.example.net/webhooks/banij-api');

        // Its own www, but a hosting page answers there, not the storefront.
        $this->answer = fn (HttpRequest $request) => str_contains($request->url(), 'www.')
            ? Http::response('<html>Welcome</html>', 200)
            : Http::response('', 308, ['Location' => 'https://www.shop.example.com/webhooks/banij-api']);
        keepArrivingSend($this->website, subject: 2);

        expect($this->endpoint->refresh()->url)->toBe('https://shop.example.com/webhooks/banij-api');
    });
});

describe('a website whose own address changed', function () {
    it('is followed only when its store answered that it moved, off the scheduler', function () {
        Queue::fake();
        // Its own domain is verified and serving now; the store was connected at the old one.
        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'newshop.example.com']);
        $this->website->forceFill(['domain' => 'newshop.example.com'])->save();

        // Working where it is: left alone.
        app(RecoverWebsiteConnections::class)->handle();
        Queue::assertNotPushed(FollowWebsiteAddress::class);

        $this->website->forceFill(['connection_problem' => 'moved'])->save();
        app(RecoverWebsiteConnections::class)->handle();

        Queue::assertPushed(FollowWebsiteAddress::class, fn ($job) => $job->url === 'https://newshop.example.com/webhooks/banij-api');
    });
});

describe('a store flagged as needing a person', function () {
    it('is sent a signed test by itself once an hour, and at once on a new version, never while it is fine', function () {
        Queue::fake();
        $recover = app(RecoverWebsiteConnections::class);

        $recover->handle();
        Queue::assertNotPushed(CheckWebsiteConnection::class);

        $this->website->forceFill(['connection_problem' => 'secret_mismatch'])->save();
        $recover->handle();
        $recover->handle();
        Queue::assertPushed(CheckWebsiteConnection::class, 1);

        // The store updates: checked at once, not an hour later.
        StoreInstallation::query()->create(['website_id' => $this->website->id, 'version' => '1.5.0', 'seen_at' => now()]);
        $recover->handle();
        Queue::assertPushed(CheckWebsiteConnection::class, 2);

        $this->travel(RecoverWebsiteConnections::CHECK_EVERY_MINUTES + 1)->minutes();
        $recover->handle();
        Queue::assertPushed(CheckWebsiteConnection::class, 3);
    });

    it('clears the flag when the store takes the test, and keeps it when it does not', function () {
        $this->website->forceFill(['connection_problem' => 'secret_mismatch', 'connection_problem_since' => now()])->save();
        $this->storeSecret = 'a-secret-the-store-still-holds';

        (new CheckWebsiteConnection($this->endpoint->id))->handle(app(TestWebhookEndpoint::class), app(RecomputeWebsiteConnectionHealth::class));
        expect($this->website->refresh()->connection_problem)->toBe('secret_mismatch');

        // Updated to 1.5.0, it has fetched the right secret.
        $this->storeSecret = $this->secret;
        (new CheckWebsiteConnection($this->endpoint->id))->handle(app(TestWebhookEndpoint::class), app(RecomputeWebsiteConnectionHealth::class));

        expect($this->website->refresh())->connection_problem->toBeNull()
            ->last_delivery_at->not->toBeNull();
    });
});

describe('a webhook address typed by hand', function () {
    it('is moved off a bare domain or a misspelt path, to where every store answers, once the store says it is not there', function (string $typed) {
        Queue::fake();
        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.example.com']);
        $this->endpoint->forceFill(['url' => $typed])->save();

        app(RecoverWebsiteConnections::class)->handle();
        Queue::assertNotPushed(FollowWebsiteAddress::class);

        $this->website->forceFill(['connection_problem' => 'not_found'])->save();
        app(RecoverWebsiteConnections::class)->handle();

        Queue::assertPushed(FollowWebsiteAddress::class, fn ($job) => $job->url === 'https://shop.example.com/webhooks/banij-api');
    })->with(['the bare domain' => 'https://shop.example.com', 'the home page' => 'https://shop.example.com/', 'a misspelt path' => 'https://shop.example.com/weebhooks/feriwala']);

    it('switches only after a signed test at the new path is acknowledged', function () {
        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.example.com']);
        $this->endpoint->forceFill(['url' => 'https://shop.example.com'])->save();
        $this->answer = fn (HttpRequest $request) => str_ends_with($request->url(), '/webhooks/banij-api')
            ? Http::response(['status' => 'ok'], 200)
            : Http::response(['message' => 'The POST method is not supported for route /.'], 405);

        (new FollowWebsiteAddress($this->endpoint->id, 'https://shop.example.com/webhooks/banij-api'))->handle(app(RepointWebhookEndpoint::class));

        expect($this->endpoint->refresh()->url)->toBe('https://shop.example.com/webhooks/banij-api');
    });

    it('is completed when staff give a domain on its own', function (string $typed) {
        $result = app(ManageWebhookEndpoint::class)->configure($this->website, User::factory()->create(), $typed, asGiven: true);

        expect($result['endpoint']->url)->toBe('https://shop.example.com/webhooks/banij-api');
    })->with(['https://shop.example.com', 'https://shop.example.com/']);
});

describe('deliveries that used to get stuck', function () {
    it('locks under a new name that lets go by itself', function () {
        $middleware = (new DeliverWebhook(42))->middleware()[0];

        expect($middleware)->toBeInstanceOf(WithoutOverlapping::class)
            ->and($middleware->key)->toBe('webhook-attempt:42')
            ->and($middleware->expiresAfter)->toBe(180);
    });

    it('makes a last attempt again when it was cut short, never past nine', function () {
        $delivery = keepArrivingSend($this->website);
        $delivery->forceFill(['state' => WebhookDeliveryState::Pending, 'attempt' => 9])->save();

        app(AttemptWebhookDelivery::class)->handle($delivery->id);

        expect($delivery->refresh()->attempt)->toBe(9)
            ->and($delivery->state)->toBe(WebhookDeliveryState::Delivered);
    });

    it('sends a waiting update again when a change is merged into it', function () {
        Queue::fake();

        app(PublishWebsiteEvent::class)->handle($this->website, WebhookEvent::WebsiteUpdated, ['n' => 1], 'website', $this->website->id);
        app(PublishWebsiteEvent::class)->handle($this->website, WebhookEvent::WebsiteUpdated, ['n' => 2], 'website', $this->website->id);

        expect(WebhookDelivery::query()->count())->toBe(1);
        Queue::assertPushed(DeliverWebhook::class, 2);
    });

    it('closes what was waiting when the webhook is switched off', function () {
        Queue::fake();
        $waiting = app(PublishWebsiteEvent::class)->handle($this->website, WebhookEvent::WebsiteUpdated, ['n' => 1], 'website', $this->website->id);

        app(ManageWebhookEndpoint::class)->disable($this->endpoint, $this->account->owner);

        expect($waiting->refresh()->state)->toBe(WebhookDeliveryState::Failed)
            ->and($waiting->last_error)->toBe('The webhook was switched off.');
    });

    it('says who is calling and asks for JSON', function () {
        keepArrivingSend($this->website);

        expect($this->sent[0]->header('User-Agent')[0])->toBe(WebhookSender::USER_AGENT)
            ->and($this->sent[0]->header('Accept')[0])->toBe('application/json');
    });

    it('uses the last answer of the last ten minutes when a name lookup fails for a moment', function () {
        $resolver = new class(app(CacheFactory::class)) extends DnsHostResolver
        {
            public bool $down = false;

            protected function lookup(string $host, int $type): array|false
            {
                if ($this->down) {
                    return false;
                }

                return $type === DNS_A ? [['ip' => '93.184.216.34']] : false;
            }
        };

        expect($resolver->resolve('shop.example.com'))->toBe(['93.184.216.34']);

        $resolver->down = true;
        expect($resolver->resolve('shop.example.com'))->toBe(['93.184.216.34']);

        $this->travel(DnsHostResolver::KEEP_LAST_ANSWER_MINUTES + 1)->minutes();
        expect($resolver->resolve('shop.example.com'))->toBe([]);
    });
});

describe('for staff', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::Admin);
    });

    it('sends a signed test and says whether the store took it', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.websites.webhook.test', $this->website->public_id))
            ->assertRedirect(route('admin.websites.integration.show', $this->website->public_id))
            ->assertInertiaFlash('toast.type', 'success');

        $this->answer = fn () => Http::response('<html>Hosting page</html>', 200);

        $this->actingAs($this->admin)
            ->post(route('admin.websites.webhook.test', $this->website->public_id))
            ->assertInertiaFlash('toast.type', 'error');

        // A store on 1.5.0 says why it refused: staff are told.
        $this->answer = fn () => Http::response(['error' => 'invalid_signature', 'reason' => 'no_secret'], 401);

        $this->actingAs($this->admin)
            ->post(route('admin.websites.webhook.test', $this->website->public_id))
            ->assertInertiaFlash('toast.message', __('website.connection.test.failed', [
                'answer' => __('website.integration.errors.answered', ['status' => 401]).' (no_secret)',
            ]));

        $this->actingAs($this->account->owner)
            ->post(route('admin.websites.webhook.test', $this->website->public_id))
            ->assertForbidden();
    });

    it('prints, website by website, what the store answered and what its calls were refused for', function () {
        $this->storeSecret = 'other';
        keepArrivingSend($this->website);

        $this->artisan('websites:connections', ['--why' => true])
            ->expectsOutputToContain('Problem: secret_mismatch')
            ->expectsOutputToContain('invalid_signature')
            ->expectsOutputToContain('1 website(s) with something refused in the last 7 days. Nothing was changed.')
            ->assertSuccessful();
    });
});
