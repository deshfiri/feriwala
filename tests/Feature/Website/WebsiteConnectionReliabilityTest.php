<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Website\Actions\DispatchDueWebhookRetries;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Actions\MoveWebsiteStatus;
use App\Domain\Website\Actions\NotifyStaffAboutWebsite;
use App\Domain\Website\Actions\PublishWebsiteEvent;
use App\Domain\Website\Actions\RecomputeWebsiteConnectionHealth;
use App\Domain\Website\Actions\RecoverWebsiteConnections;
use App\Domain\Website\Actions\SweepWebsiteLifecycle;
use App\Domain\Website\Actions\SyncWebsiteProduct;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteServiceStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteStatusChangeSource;
use App\Domain\Website\Enums\WebsiteStatusReason;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteProduct;
use App\Notifications\Website\WebsiteNeedsAttention;
use App\Notifications\Website\WebsiteRenewalDue;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Partner storefront connections that put themselves right (2026-12-18).
 *
 * Connections used to fail over time and stay failed: health was read from
 * webhooks alone, a lost delivery waited forever, a given-up one waited for a
 * person, and an ended domain or hosting date on record took a working shop
 * offline. These hold the platform to recovering by itself, to telling staff
 * only what needs a person, and to touching nothing on a working website.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    Notification::fake();

    $this->account = websiteTestAccount(extra: [
        PackageFeature::DropshippingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    // What the fake storefront answers; a test changes it to make it fail.
    $this->answer = 200;
    Http::fake(fn (HttpRequest $request) => Http::response('ok', $this->answer));

    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.example.com/feriwala/webhooks');
});

/**
 * A published selection on the website.
 */
function connectionTestSelection(Website $website): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);

    websiteTestOwnsSelection($selection, 100);

    return $selection;
}

/**
 * Spend every retry on a delivery the storefront keeps refusing.
 */
function connectionTestGiveUp(WebhookDelivery $delivery): WebhookDelivery
{
    $delivery->refresh()->forceFill([
        'state' => WebhookDeliveryState::Retrying,
        'attempt' => 8,
        'dispatched_at' => now()->subMinute(),
        'next_retry_at' => now()->subSecond(),
    ])->save();

    app(DispatchDueWebhookRetries::class)->handle();

    return $delivery->refresh();
}

function connectionTestRefresh(Website $website): ?WebhookDelivery
{
    return WebhookDelivery::query()
        ->where('website_id', $website->id)
        ->where('event_type', WebhookEvent::WebsiteUpdated->value)
        ->latest('id')
        ->first();
}

describe('recovering what did not arrive', function () {
    it('puts right a given-up product update with one refresh once the store answers again', function () {
        $this->answer = 500;
        $selection = connectionTestSelection($this->website);
        $given = connectionTestGiveUp(app(SyncWebsiteProduct::class)->handle($selection, WebhookEvent::ProductUpdated));

        expect($given->state)->toBe(WebhookDeliveryState::Failed)
            ->and($selection->refresh()->sync_status)->toBe(WebsiteSyncStatus::Failed)
            ->and($this->website->refresh()->connection_health)->toBe(WebsiteConnectionHealth::Failing);

        // The store is still down: a refresh goes out, and is retried like any delivery.
        expect(app(RecoverWebsiteConnections::class)->handle()['refreshed'])->toBe(1)
            ->and(connectionTestRefresh($this->website)->state)->toBe(WebhookDeliveryState::Retrying);

        // Not a second one while the first is on its way.
        expect(app(RecoverWebsiteConnections::class)->handle()['refreshed'])->toBe(0);

        // The store comes back and takes it: everything it missed is made good.
        $this->answer = 200;
        $this->travel(11)->seconds();
        app(DispatchDueWebhookRetries::class)->handle();

        expect(connectionTestRefresh($this->website)->state)->toBe(WebhookDeliveryState::Delivered)
            ->and(SyncQueueFailure::query()->where('website_id', $this->website->id)->unresolved()->count())->toBe(0)
            ->and($selection->refresh()->sync_status)->toBe(WebsiteSyncStatus::Synced)
            ->and($this->website->refresh()->connection_health)->toBe(WebsiteConnectionHealth::Healthy);
    });

    it('sends a refresh again at most once an hour while the store cannot be reached', function () {
        $this->answer = 500;
        connectionTestGiveUp(app(SyncWebsiteProduct::class)->handle(connectionTestSelection($this->website), WebhookEvent::ProductUpdated));

        app(RecoverWebsiteConnections::class)->handle();
        connectionTestGiveUp(connectionTestRefresh($this->website));

        expect(app(RecoverWebsiteConnections::class)->handle()['refreshed'])->toBe(0);

        $this->travel(RecoverWebsiteConnections::REFRESH_EVERY_MINUTES + 1)->minutes();

        expect(app(RecoverWebsiteConnections::class)->handle()['refreshed'])->toBe(1)
            ->and(WebhookDelivery::query()->where('event_type', WebhookEvent::WebsiteUpdated->value)->count())->toBe(2);
    });

    it('sends a given-up order update again by itself once the store is heard from, three times at most', function () {
        $this->answer = 500;
        $order = connectionTestGiveUp(app(PublishWebsiteEvent::class)->handle(
            $this->website, WebhookEvent::OrderStatusChanged, ['id' => 'ORD-1'], 'order', 1,
        ));
        $failure = SyncQueueFailure::query()->where('webhook_delivery_id', $order->id)->firstOrFail();

        // Nothing heard from the store since: nothing to gain by sending it again.
        expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(0);

        foreach ([1, 2, 3] as $round) {
            $this->travel(RecoverWebsiteConnections::REFRESH_EVERY_MINUTES + 1)->minutes();
            $this->website->forceFill(['last_api_seen_at' => now()])->save();

            expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(1)
                ->and($failure->refresh()->retry_count)->toBe($round)
                ->and($failure->last_retried_by)->toBeNull()
                ->and($order->refresh()->event_id)->toBe($order->event_id);
        }

        // An order update is not something a refresh carries.
        expect(WebhookDelivery::query()->where('event_type', WebhookEvent::WebsiteUpdated->value)->exists())->toBeFalse();

        // After three, a person decides.
        $this->travel(RecoverWebsiteConnections::REFRESH_EVERY_MINUTES + 1)->minutes();
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(0);

        // The store takes the next one: delivered, and resolved.
        $this->answer = 200;
        $failure->forceFill(['retry_count' => 0])->save();
        $this->travel(RecoverWebsiteConnections::REFRESH_EVERY_MINUTES + 1)->minutes();
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        app(RecoverWebsiteConnections::class)->handle();

        expect($order->refresh()->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($failure->refresh()->resolved_at)->not->toBeNull();
    });

    it('is never held up by old updates a newer one replaced, however many there are', function () {
        Queue::fake();

        // Twenty orders, each with two given-up updates: more replaced ones
        // than one pass takes, and all of them older than the ones to send.
        $given = fn (int $order, WebhookEvent $event, int $minutesAgo) => SyncQueueFailure::create([
            'website_id' => $this->website->id,
            'kind' => SyncQueueFailure::KIND_WEBHOOK,
            'webhook_delivery_id' => WebhookDelivery::create([
                'event_id' => (string) Str::ulid(),
                'website_id' => $this->website->id,
                'event_type' => $event,
                'payload_version' => 1,
                'payload' => ['event' => $event->value],
                'subject_type' => 'order',
                'subject_id' => $order,
                'state' => WebhookDeliveryState::Failed,
                'attempt' => 9,
            ])->id,
            'error' => 'The storefront answered 500.',
            'attempts' => 9,
            'failed_at' => now()->subMinutes($minutesAgo),
        ]);

        foreach (range(1, 20) as $order) {
            $given($order, WebhookEvent::OrderStatusChanged, 120);
        }

        $newest = collect(range(1, 20))->map(fn (int $order) => $given($order, WebhookEvent::OrderCancelled, 60)->webhook_delivery_id);

        $this->website->forceFill(['last_api_seen_at' => now()])->save();

        expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(20)
            ->and(WebhookDelivery::query()->where('state', WebhookDeliveryState::Retrying->value)->orderBy('id')->pluck('id')->all())
            ->toBe($newest->sort()->values()->all());
    });

    it('queues a first delivery whose job was lost, with the changes merged into it since', function () {
        Queue::fake();
        $selection = connectionTestSelection($this->website);

        $delivery = app(SyncWebsiteProduct::class)->handle($selection, WebhookEvent::ProductUpdated);
        Queue::assertPushed(DeliverWebhook::class, 1);

        expect(app(DispatchDueWebhookRetries::class)->handle())->toBe(0);

        // The queued job never ran: picked up again after a quarter of an hour, once.
        $this->travel(DispatchDueWebhookRetries::REQUEUE_AFTER_MINUTES + 1)->minutes();

        expect(app(DispatchDueWebhookRetries::class)->handle())->toBe(1)
            ->and(app(DispatchDueWebhookRetries::class)->handle())->toBe(0)
            ->and($delivery->refresh()->state)->toBe(WebhookDeliveryState::Pending);
        Queue::assertPushed(DeliverWebhook::class, 2);
    });

    it('lets go of a delivery\'s lock by itself, so a killed worker cannot hold it for good', function () {
        $middleware = (new DeliverWebhook(1))->middleware()[0];

        expect($middleware)->toBeInstanceOf(WithoutOverlapping::class)
            ->and($middleware->expiresAfter)->toBe(180);
    });

    it('tries a long-waiting update at once when another has landed since, not on an API call alone', function () {
        $this->answer = 500;
        $delivery = app(SyncWebsiteProduct::class)->handle(connectionTestSelection($this->website), WebhookEvent::ProductUpdated);
        $delivery->refresh()->forceFill([
            'attempt' => 7,
            'dispatched_at' => now()->subHour(),
            'next_retry_at' => now()->addHours(6),
        ])->save();

        // The store calls the API, but its webhook address may still be broken.
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        expect(app(RecoverWebsiteConnections::class)->handle()['hurried'])->toBe(0);

        // Another update lands: it takes deliveries again.
        $this->answer = 200;
        app(SyncWebsiteProduct::class)->handle(connectionTestSelection($this->website), WebhookEvent::ProductUpdated);

        expect(app(RecoverWebsiteConnections::class)->handle()['hurried'])->toBe(1)
            ->and(app(DispatchDueWebhookRetries::class)->handle())->toBe(1)
            ->and($delivery->refresh()->state)->toBe(WebhookDeliveryState::Delivered);
    });

    it('never sends an old order update again over a newer one', function () {
        $this->answer = 500;
        $publish = fn (string $status) => app(PublishWebsiteEvent::class)->handle(
            $this->website, WebhookEvent::OrderStatusChanged, ['id' => 'ORD-1', 'status' => $status], 'order', 1,
        );
        $confirmed = connectionTestGiveUp($publish('confirmed'));
        $shipped = connectionTestGiveUp($publish('shipped'));

        $this->travel(1)->minutes();
        $this->website->forceFill(['last_api_seen_at' => now()])->save();

        // Only the newest is sent again.
        $retries = fn (WebhookDelivery $delivery) => SyncQueueFailure::query()->where('webhook_delivery_id', $delivery->id)->value('retry_count');

        expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(1)
            ->and($retries($shipped))->toBe(1)
            ->and($retries($confirmed))->toBe(0);

        // A newer one lands: the older given-up one is behind it, resolved, and never sent.
        $this->answer = 200;
        $publish('delivered');

        expect(SyncQueueFailure::query()->where('webhook_delivery_id', $confirmed->id)->value('resolved_at'))->not->toBeNull()
            ->and(SyncQueueFailure::query()->where('webhook_delivery_id', $shipped->id)->value('resolved_at'))->not->toBeNull();

        $this->travel(RecoverWebsiteConnections::REFRESH_EVERY_MINUTES + 1)->minutes();
        expect(app(RecoverWebsiteConnections::class)->handle()['retried'])->toBe(0)
            ->and($retries($confirmed))->toBe(0);
    });

    it('tells every synchronised storefront to read its catalogue again once a day', function () {
        Queue::fake();
        $quiet = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        $suspended = Website::factory()->forAccount(websiteTestAccount())->active()->create();
        app(ManageWebhookEndpoint::class)->configure($suspended, $suspended->businessAccount->owner, 'https://other.example.com/feriwala/webhooks');
        $suspended->forceFill(['status' => WebsiteStatus::Suspended])->save();

        expect(app(RecoverWebsiteConnections::class)->refreshAll())->toBe(1)
            ->and(connectionTestRefresh($this->website))->not->toBeNull()
            ->and(connectionTestRefresh($quiet))->toBeNull()
            ->and(connectionTestRefresh($suspended))->toBeNull();

        // Still on its way: not a second one.
        expect(app(RecoverWebsiteConnections::class)->refreshAll())->toBe(0);
    });
});

describe('connection health', function () {
    it('reads degraded only when trouble lasts, failing only when the store is silent too, and tells staff only after a whole day of it', function () {
        $this->answer = 500;
        $delivery = app(SyncWebsiteProduct::class)->handle(connectionTestSelection($this->website), WebhookEvent::ProductUpdated);
        $health = app(RecomputeWebsiteConnectionHealth::class);

        expect($this->website->refresh()->connection_health)->toBe(WebsiteConnectionHealth::Healthy);

        $this->travel(RecomputeWebsiteConnectionHealth::SUSTAINED_MINUTES + 1)->minutes();
        $this->website->forceFill(['last_api_seen_at' => now()])->save();

        expect($health->handle($this->website->id))->toBe(WebsiteConnectionHealth::Degraded);
        Notification::assertNotSentTo($this->staff, WebsiteNeedsAttention::class);

        $this->travel(RecomputeWebsiteConnectionHealth::SILENT_HOURS + 1)->hours();

        expect($health->handle($this->website->id))->toBe(WebsiteConnectionHealth::Failing);
        // Failing for hours is not yet a major problem: repairs are still being tried.
        Notification::assertNotSentTo($this->staff, WebsiteNeedsAttention::class);

        $this->travel(RecomputeWebsiteConnectionHealth::NOT_RECEIVING_HOURS)->hours();

        expect($health->handle($this->website->id))->toBe(WebsiteConnectionHealth::Failing)
            ->and($health->handle($this->website->id))->toBe(WebsiteConnectionHealth::Failing);
        Notification::assertSentToTimes($this->staff, WebsiteNeedsAttention::class, 1);
        Notification::assertSentTo($this->staff, WebsiteNeedsAttention::class, fn (WebsiteNeedsAttention $notification) => $notification->reason === 'failing'
            && $notification->websiteId === $this->website->public_id);

        // The store takes the update: healthy again.
        $this->answer = 200;
        $delivery->refresh()->forceFill(['next_retry_at' => now()->subSecond()])->save();
        app(DispatchDueWebhookRetries::class)->handle();

        expect($this->website->refresh()->connection_health)->toBe(WebsiteConnectionHealth::Healthy);
    });

    it('never tells staff of a running store that is only slow to take updates, and tells of a failing one once a week', function () {
        // The store keeps calling the API; only its updates fail.
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        $this->answer = 500;
        connectionTestGiveUp(app(SyncWebsiteProduct::class)->handle(connectionTestSelection($this->website), WebhookEvent::ProductUpdated));
        $health = app(RecomputeWebsiteConnectionHealth::class);

        $this->travel(RecomputeWebsiteConnectionHealth::NOT_RECEIVING_HOURS + 1)->hours();
        $this->website->forceFill(['last_api_seen_at' => now()])->save();
        $health->handle($this->website->id);
        app(RecoverWebsiteConnections::class)->handle();

        expect($this->website->refresh()->connection_health)->toBe(WebsiteConnectionHealth::Degraded);
        Notification::assertNothingSentTo($this->staff);

        // The store goes silent too, for good: told once, and not again for a week.
        $this->travel(RecomputeWebsiteConnectionHealth::SILENT_HOURS + 1)->hours();
        $health->handle($this->website->id);
        $this->travel(1)->days();
        $health->handle($this->website->id);

        Notification::assertSentToTimes($this->staff, WebsiteNeedsAttention::class, 1);

        // A deploy clears the cache: what was told is still not told again.
        DatabaseNotification::query()->create([
            'id' => Notification::sent($this->staff, WebsiteNeedsAttention::class)->first()->id,
            'type' => WebsiteNeedsAttention::class, 'notifiable_type' => $this->staff->getMorphClass(), 'notifiable_id' => $this->staff->getKey(), 'data' => [],
        ]);
        Cache::flush();
        $health->handle($this->website->id);

        Notification::assertSentToTimes($this->staff, WebsiteNeedsAttention::class, 1);

        $this->travel(NotifyStaffAboutWebsite::QUIET_DAYS)->days();
        $health->handle($this->website->id);

        Notification::assertSentToTimes($this->staff, WebsiteNeedsAttention::class, 2);
    });
});

describe('the website staying on', function () {
    it('switches a website back on within minutes once its account may have one again', function () {
        $this->account->currentPackage()->update(['status' => UserPackageStatus::Expired]);
        app(SweepWebsiteLifecycle::class)->handle();

        expect($this->website->refresh()->status)->toBe(WebsiteStatus::GracePeriod)
            ->and(app(SweepWebsiteLifecycle::class)->restoreReady())->toBe(0);

        $this->account->currentPackage()->update(['status' => UserPackageStatus::Active]);

        expect(app(SweepWebsiteLifecycle::class)->restoreReady())->toBe(1)
            ->and($this->website->refresh()->status)->toBe(WebsiteStatus::Active);
    });

    it('flags a term that ended while the website was held back, once it is back', function () {
        $this->account->currentPackage()->update(['status' => UserPackageStatus::Expired]);
        app(SweepWebsiteLifecycle::class)->handle();

        // Ended, and marked so, while the website was not active.
        WebsiteDomain::factory()->expiringIn(-1)->create(['website_id' => $this->website->id, 'status' => WebsiteServiceStatus::Expired]);

        $this->account->currentPackage()->update(['status' => UserPackageStatus::Active]);
        app(SweepWebsiteLifecycle::class)->restoreReady();

        expect($this->website->refresh()->status)->toBe(WebsiteStatus::DomainRenewalPending)
            ->and($this->website->status->isLive())->toBeTrue();
    });

    it('tells staff of a term falling due on its last day only', function () {
        WebsiteDomain::factory()->expiringIn(30)->create(['website_id' => $this->website->id]);

        app(SweepWebsiteLifecycle::class)->handle();

        Notification::assertSentToTimes($this->account->owner, WebsiteRenewalDue::class, 1);
        Notification::assertNotSentTo($this->staff, WebsiteNeedsAttention::class);

        // 14 and 7 days out: the partner is reminded, staff are not.
        foreach ([17, 7] as $days) {
            $this->travel($days)->days();
            app(SweepWebsiteLifecycle::class)->handle();
        }

        Notification::assertNotSentTo($this->staff, WebsiteNeedsAttention::class);

        $this->travel(5)->days();
        app(SweepWebsiteLifecycle::class)->handle();

        Notification::assertSentTo($this->staff, WebsiteNeedsAttention::class, fn (WebsiteNeedsAttention $notification) => $notification->reason === 'term_due'
            && $notification->details['service'] === 'domain'
            && in_array($notification->details['days'], [0, 1], true));
    });
});

describe('websites:connections', function () {
    beforeEach(function () {
        // Offline because an ended domain date took it down, under the old rule.
        $this->offline = $this->website;
        $this->selection = connectionTestSelection($this->offline);
        WebsiteDomain::factory()->expiringIn(-3)->create(['website_id' => $this->offline->id, 'status' => WebsiteServiceStatus::Expired]);
        app(MoveWebsiteStatus::class)->handle(
            $this->offline,
            WebsiteStatus::TemporarilyDisabled,
            WebsiteStatusChangeSource::Scheduler,
            new StatusChange(reason: WebsiteStatusReason::DomainExpired->value),
        );

        // Offline for another reason.
        $this->held = Website::factory()->forAccount(websiteTestAccount())->create(['status' => WebsiteStatus::TemporarilyDisabled]);

        $this->backups = fn () => glob(storage_path('app/repairs/website-connections-*.json')) ?: [];
        foreach (($this->backups)() as $file) {
            unlink($file);
        }
    });

    afterEach(function () {
        foreach (($this->backups)() as $file) {
            unlink($file);
        }
    });

    it('reports how each connection stands, and changes nothing', function () {
        $this->artisan('websites:connections')
            ->expectsOutputToContain('2 open website(s); 1 taken offline by an ended term. Nothing was changed.')
            ->expectsOutputToContain('--website='.$this->offline->public_id)
            ->assertSuccessful();

        expect($this->offline->refresh()->status)->toBe(WebsiteStatus::TemporarilyDisabled)
            ->and($this->held->refresh()->status)->toBe(WebsiteStatus::TemporarilyDisabled);
    });

    it('switches back on only the named websites an ended term took offline, flagged, and touches nothing else', function () {
        $before = $this->selection->refresh()->only(['status', 'price', 'published_at', 'sync_status']);

        $this->artisan('websites:connections', ['--apply' => true])->assertFailed();
        expect($this->offline->refresh()->status)->toBe(WebsiteStatus::TemporarilyDisabled);

        $this->artisan('websites:connections', ['--apply' => true, '--website' => [$this->offline->public_id, $this->held->public_id]])
            ->expectsOutputToContain('1 of 2 website(s) switched back on.')
            ->assertSuccessful();

        expect($this->offline->refresh()->status)->toBe(WebsiteStatus::DomainRenewalPending)
            ->and($this->offline->status->isLive())->toBeTrue()
            ->and($this->offline->statusHistory()->pluck('reason')->all())->toContain('switched_back_on', 'domain_ended')
            ->and($this->held->refresh()->status)->toBe(WebsiteStatus::TemporarilyDisabled)
            ->and($this->selection->refresh()->only(['status', 'price', 'published_at', 'sync_status']))->toEqual($before)
            ->and(($this->backups)())->toHaveCount(1);

        // Again: nothing left to do.
        $this->artisan('websites:connections', ['--apply' => true, '--website' => [$this->offline->public_id]])
            ->expectsOutputToContain('0 of 1 website(s) switched back on.')
            ->assertSuccessful();
    });
});
