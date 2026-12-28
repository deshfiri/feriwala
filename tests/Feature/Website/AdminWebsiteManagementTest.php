<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteServiceStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCredential;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Queries\WebsiteConnectionStatus;
use App\Models\User;
use App\Notifications\Website\WebsiteNeedsAttention;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Staff managing a partner's website as fully as the partner can (D83): its
 * coupons and its connection on the partner's own screens, how every website's
 * store is connected at a glance, and the website's own page in parts.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    Http::fake(fn (HttpRequest $request) => Http::response('ok', 200));

    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

/**
 * A website standing in one connection state, made the way it happens.
 */
function adminWebsiteInState(string $state, Website $website): Website
{
    $hook = fn () => [
        app(ManageWebhookEndpoint::class)->configure($website, $website->businessAccount->owner, 'https://'.Str::lower(Str::random(8)).'.example.com/hooks'),
        storefrontCredential($website),
    ];
    $delivery = fn (WebhookDeliveryState $state) => WebhookDelivery::create([
        'event_id' => (string) Str::ulid(),
        'website_id' => $website->id,
        'event_type' => WebhookEvent::ProductUpdated,
        'payload_version' => 1,
        'payload' => ['event' => 'product.updated'],
        'state' => $state,
        'attempt' => 1,
        'next_retry_at' => $state === WebhookDeliveryState::Retrying ? now()->addMinutes(10) : null,
    ]);

    match ($state) {
        'being_built' => $website->forceFill(['status' => WebsiteStatus::Development])->save(),
        'not_serving' => $website->forceFill(['status' => WebsiteStatus::Suspended])->save(),
        'failing' => $website->forceFill(['connection_health' => WebsiteConnectionHealth::Failing])->save(),
        'term_ended' => [
            $hook(),
            $website->forceFill(['status' => WebsiteStatus::DomainRenewalPending])->save(),
            WebsiteDomain::factory()->expiringIn(-1)->create(['website_id' => $website->id, 'status' => WebsiteServiceStatus::Expired]),
        ],
        'never_called' => [$hook(), $website->forceFill(['api_connected_at' => null])->save()],
        'no_credential' => [$hook(), WebsiteCredential::query()->where('website_id', $website->id)->update(['revoked_at' => now(), 'revoked_reason' => 'Lost'])],
        'no_webhook' => storefrontCredential($website),
        'retrying' => [$hook(), $website->forceFill(['connection_health' => WebsiteConnectionHealth::Degraded])->save(), $delivery(WebhookDeliveryState::Retrying)],
        'degraded' => [$hook(), $website->forceFill(['connection_health' => WebsiteConnectionHealth::Degraded])->save()],
        'sending' => [$hook(), $delivery(WebhookDeliveryState::Pending)],
        'connected' => [$hook(), $delivery(WebhookDeliveryState::Delivered)],
        // What only a person can put right, named by the last answer (D85).
        'secret_mismatch', 'moved', 'not_found', 'blocked', 'store_read_back', 'address_refused', 'tls' => [
            $hook(), $website->forceFill(['connection_problem' => $state, 'connection_problem_since' => now()])->save(),
        ],
    };

    return $website->refresh();
}

describe('how a website\'s store is connected', function () {
    it('reads every state the way staff need it', function (string $state, string $status) {
        $website = adminWebsiteInState($state, $this->website);

        expect(app(WebsiteConnectionStatus::class)->of($website))->toMatchArray([
            'state' => $state,
            'status' => $status,
            'label' => __('website.connection.statuses.'.$status),
            'reason' => __('website.connection.reasons.'.$state),
        ]);
    })->with(collect(WebsiteConnectionStatus::STATES)->map(fn (string $status, string $state) => [$state, $status])->all());

    it('keeps its one statement in step with what each status means', function () {
        $sql = WebsiteConnectionStatus::SQL;
        $inList = function (string $prefix) use ($sql): array {
            preg_match('/'.preg_quote($prefix, '/').' \(([^)]*)\)/', $sql, $match);

            return collect(explode(',', $match[1] ?? ''))->map(fn ($value) => trim($value, " '"))->filter()->sort()->values()->all();
        };

        $syncing = collect(WebsiteStatus::cases())->filter->acceptsSync()->map->value->sort()->values()->all();
        $building = collect(WebsiteStatus::cases())->filter->isBeingBuilt()->map->value
            ->reject(fn ($value) => $value === WebsiteStatus::ApiConnectionPending->value)->sort()->values()->all();

        expect($inList('WHEN websites.status NOT IN'))->toBe($syncing)
            ->and($inList('WHEN websites.status IN'))->toBe($building)
            ->and(array_keys(WebsiteConnectionStatus::STATES))->toEqualCanonicalizing(
                collect(Lang::get('website.connection.reasons'))->keys()->all(),
            )
            ->and(WebsiteConnectionStatus::STATUSES)->toEqualCanonicalizing(collect(Lang::get('website.connection.statuses'))->keys()->all())
            ->and(collect(Lang::get('website.connection.statuses', [], 'bn'))->keys()->all())->toEqualCanonicalizing(WebsiteConnectionStatus::STATUSES)
            ->and(collect(Lang::get('website.connection.reasons', [], 'bn'))->keys()->all())->toEqualCanonicalizing(array_keys(WebsiteConnectionStatus::STATES));
    });

    it('lists every website with it, counts them, and narrows the list to one', function () {
        adminWebsiteInState('connected', $this->website);
        $failing = adminWebsiteInState('failing', Website::factory()->forAccount(websiteTestAccount())->active()->create());
        adminWebsiteInState('degraded', Website::factory()->forAccount(websiteTestAccount())->active()->create());

        $this->actingAs($this->admin)
            ->get(route('admin.websites.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/websites/index')
                ->has('websites.data', 3)
                ->where('connections', fn ($tiles) => collect($tiles)->pluck('count', 'value')->only(['action_required', 'degraded', 'connected'])->all() === ['action_required' => 1, 'degraded' => 1, 'connected' => 1]));

        $this->actingAs($this->admin)
            ->get(route('admin.websites.index', ['connection' => 'action_required']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('websites.data', 1)
                ->where('websites.data.0.id', $failing->public_id)
                ->where('websites.data.0.connection.status', 'action_required')
                ->where('filters.connection', 'action_required'));

        // Each row leads straight to the part that opens first for whoever looks.
        $this->actingAs($this->admin)
            ->get(route('admin.websites.index', ['connection' => 'action_required']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('websites.data.0.url', route('admin.websites.integration.show', $failing->public_id)));

        $viewer = User::factory()->staff()->create();
        $viewer->givePermissionTo('website.view');
        $this->actingAs($viewer)
            ->get(route('admin.websites.index', ['connection' => 'action_required']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('websites.data.0.url', route('admin.websites.section', [$failing->public_id, 'status-and-history'])));

        // Anything else asked for is ignored, never put into a query.
        $this->actingAs($this->admin)
            ->get(route('admin.websites.index', ['connection' => "x') OR 1=1 --"]))
            ->assertInertia(fn (Assert $page) => $page->has('websites.data', 3)->where('filters.connection', null));
    });
});

describe('finding a website', function () {
    it('finds one by its address without the dashes, or its name\'s words in any order', function () {
        $rupa = Website::factory()->forAccount(websiteTestAccount())->active()->create(['name' => 'Rupa Fashion House', 'domain' => 'rupa-fashion.com']);

        foreach (['rupafashion', 'house rupa'] as $typed) {
            $this->actingAs($this->admin)
                ->get(route('admin.websites.index', ['search' => $typed]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('websites.data', 1)
                    ->where('websites.data.0.id', $rupa->public_id));
        }
    });
});

describe('the website\'s own page, in parts', function () {
    it('is the Banij Link, status and all; staff who may only look have the status alone (D95)', function (?string $part) {
        $address = $part === null ? route('admin.websites.show', $this->website->public_id) : route('admin.websites.section', [$this->website->public_id, $part]);
        $link = route('admin.websites.integration.show', $this->website->public_id);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->get($address)->assertRedirect($link);
        $this->actingAs($this->admin)->get($address)->assertRedirect($link);

        $this->actingAs($this->admin)->get($link)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('websites/integration')->has('transitions')->has('can_delete')->has('website.history'));

        $viewer = User::factory()->staff()->create();
        $viewer->givePermissionTo('website.view');
        $status = route('admin.websites.section', [$this->website->public_id, 'status-and-history']);

        $this->actingAs($viewer)->get($link)->assertForbidden();

        if ($part !== 'status-and-history') {
            $this->actingAs($viewer)->get($address)->assertRedirect($status);
        }

        $this->actingAs($viewer)->get($status)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/websites/show')->missing('transitions'));
    })->with(['the overview' => [null], 'the plan' => ['domain-and-hosting'], 'the keys' => ['store-connection'], 'the old status page' => ['status-and-history']]);

    it('answers 404 for a part that does not exist', function () {
        $this->actingAs($this->admin)
            ->get('/admin/websites/'.$this->website->public_id.'/nowhere')
            ->assertNotFound();
    });

    it('lands back on the Banij Link a status was changed from, and on the overview from anywhere else', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.websites.integration.show', $this->website->public_id))
            ->post(route('admin.websites.status.store', $this->website->public_id), [
                'status' => WebsiteStatus::Maintenance->value, 'reason' => 'Changing the theme for Eid.',
            ])
            ->assertRedirect(route('admin.websites.integration.show', $this->website->public_id));

        foreach ([route('admin.websites.index'), 'https://elsewhere.example.com/admin/websites/X/domain-and-hosting-not'] as $from) {
            $this->actingAs($this->admin)
                ->from($from)
                ->post(route('admin.websites.status.store', $this->website->public_id), [
                    'status' => WebsiteStatus::Active->value, 'reason' => 'Eid theme is ready now.',
                ])
                ->assertRedirect(route('admin.websites.show', $this->website->public_id));

            $this->website->forceFill(['status' => WebsiteStatus::Maintenance])->save();
        }
    });

    it('lands back on the part a save was made from', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.websites.section', [$this->website->public_id, 'domain-and-hosting']))
            ->post(route('admin.websites.domains.store', $this->website->public_id), [
                'domain' => 'nasrin-fashion.com', 'registrar' => 'BTCL', 'term_months' => 12, 'make_primary' => 1,
            ])
            ->assertRedirect(route('admin.websites.section', [$this->website->public_id, 'domain-and-hosting']));

        $this->actingAs($this->admin)
            ->from(route('admin.websites.show', $this->website->public_id))
            ->post(route('admin.websites.status.store', $this->website->public_id), [
                'status' => WebsiteStatus::Maintenance->value, 'reason' => 'Changing the theme for Eid.',
            ])
            ->assertRedirect(route('admin.websites.show', $this->website->public_id));
    });
});

describe('the partner\'s coupons, for staff', function () {
    it('opens on the admin side, makes, switches off and removes one, through the partner\'s own rules', function () {
        $id = $this->website->public_id;

        $this->actingAs($this->admin)
            ->get(route('admin.websites.coupons.index', $id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('websites/coupons')->where('scope', 'admin'));

        $this->actingAs($this->admin)
            ->from(route('admin.websites.coupons.index', $id))
            ->post(route('admin.websites.coupons.store', $id), ['code' => 'eid10', 'type' => 'percent', 'value' => '10', 'applies_to' => 'all'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.websites.coupons.index', $id));

        $coupon = $this->website->coupons()->sole();
        expect($coupon->code)->toBe('EID10');

        // The same validation as the partner's.
        $this->actingAs($this->admin)
            ->post(route('admin.websites.coupons.store', $id), ['code' => 'eid10', 'type' => 'percent', 'value' => '150', 'applies_to' => 'all'])
            ->assertSessionHasErrors();

        $this->actingAs($this->admin)->patch(route('admin.websites.coupons.toggle', [$id, $coupon->public_id]), ['is_active' => false])->assertSessionHasNoErrors();
        expect($coupon->refresh()->is_active)->toBeFalse();

        $this->actingAs($this->admin)->delete(route('admin.websites.coupons.destroy', [$id, $coupon->public_id]))->assertSessionHasNoErrors();
        expect($this->website->coupons()->exists())->toBeFalse();
    });
});

describe('the partner\'s connection, for staff', function () {
    it('shows the store\'s keys only to those who may manage them, as the website page does', function () {
        adminWebsiteInState('connected', $this->website);
        $id = $this->website->public_id;

        $this->actingAs($this->admin)
            ->get(route('admin.websites.integration.show', $id))
            ->assertInertia(fn (Assert $page) => $page->where('credentials', null));

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.websites.integration.show', $id))
            ->assertInertia(fn (Assert $page) => $page->has('credentials', 1));
    });

    it('leads an alert to where it is put right, and only where the reader may go', function () {
        $id = $this->website->public_id;

        expect(WebsiteNeedsAttention::whereToGo($id, 'failing', mayEdit: true))->toBe(route('admin.websites.integration.show', $id))
            ->and(WebsiteNeedsAttention::whereToGo($id, 'not_receiving', mayEdit: false))->toBe(route('admin.websites.show', $id))
            ->and(WebsiteNeedsAttention::whereToGo($id, 'term_ended', mayEdit: false))->toBe(route('admin.websites.section', [$id, 'domain-and-hosting']));
    });

    it('shows every delivery and what failed, says how it stands, and leads to the keys only those who may change them', function () {
        adminWebsiteInState('degraded', $this->website);
        $id = $this->website->public_id;

        $this->actingAs($this->admin)
            ->get(route('admin.websites.integration.show', $id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('websites/integration')
                ->where('scope', 'admin')
                ->where('connection.status', 'degraded')
                ->where('can.manage_integration', false)
                ->has('deliveries'));

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.websites.integration.show', $id))
            ->assertInertia(fn (Assert $page) => $page->where('can.manage_integration', true));

        // The partner's own page says nothing of the staff side: only whether
        // the store is linked, in a word (2026-12-21).
        $this->actingAs($this->account->owner)
            ->get(route('websites.section', ['website' => $id, 'section' => 'storefront-update']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('websites/show')
                ->missing('connection')
                ->missing('deliveries')
                ->missing('failures')
                ->missing('recent_calls')
                ->where('link.state', 'connected'));
    });

    it('sends a failed update again and synchronises now, landing back on the admin page', function () {
        adminWebsiteInState('connected', $this->website);
        $id = $this->website->public_id;
        $failed = WebhookDelivery::create([
            'event_id' => (string) Str::ulid(),
            'website_id' => $this->website->id,
            'event_type' => WebhookEvent::OrderStatusChanged,
            'payload_version' => 1,
            'payload' => ['event' => 'order.status_changed'],
            'subject_type' => 'order',
            'subject_id' => 1,
            'state' => WebhookDeliveryState::Failed,
            'attempt' => 9,
        ]);
        SyncQueueFailure::create([
            'website_id' => $this->website->id, 'kind' => SyncQueueFailure::KIND_WEBHOOK, 'webhook_delivery_id' => $failed->id,
            'error' => 'The storefront answered 500.', 'attempts' => 9, 'failed_at' => now()->subHour(),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.websites.deliveries.retry', [$id, $failed->event_id]))
            ->assertRedirect(route('admin.websites.integration.show', $id));

        expect($failed->refresh()->state)->toBe(WebhookDeliveryState::Delivered)
            ->and($failed->retried_by)->toBe($this->admin->id);

        $this->actingAs($this->admin)
            ->post(route('admin.websites.sync.store', $id))
            ->assertRedirect(route('admin.websites.integration.show', $id));
    });

    it('refuses a partner and staff who may only look, and answers 404 for a website that does not exist', function () {
        $id = $this->website->public_id;
        $viewer = User::factory()->staff()->create();
        $viewer->givePermissionTo('website.view');

        foreach ([$this->account->owner, $viewer] as $person) {
            $this->actingAs($person)->get(route('admin.websites.coupons.index', $id))->assertForbidden();
            $this->actingAs($person)->get(route('admin.websites.integration.show', $id))->assertForbidden();
            $this->actingAs($person)->post(route('admin.websites.sync.store', $id))->assertForbidden();
            $this->actingAs($person)->post(route('admin.websites.coupons.store', $id), ['code' => 'HIJACK', 'type' => 'percent', 'value' => '10', 'applies_to' => 'all'])->assertForbidden();
        }

        expect($this->website->coupons()->exists())->toBeFalse();

        $this->actingAs($this->admin)->get(route('admin.websites.integration.show', '01HZZZZZZZZZZZZZZZZZZZZZZZ'))->assertNotFound();
    });
});
