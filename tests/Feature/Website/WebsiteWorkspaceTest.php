<?php

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Http\Controllers\Erp\WebsiteShortcutController;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The partner's website pages as one place: each knows the shop it frames, and
 * saving a part of the settings comes back to that part.
 */
beforeEach(function () {
    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
});

it('opens Manage website on the website\'s own first page, never on Website products', function () {
    $this->actingAs($this->account->owner)
        ->get(route('websites.show', $this->website->public_id))
        ->assertRedirect(route('websites.settings.section', ['website' => $this->website->public_id, 'section' => 'design']));

    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.section', ['website' => $this->website->public_id, 'section' => 'design']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('website.id', $this->website->public_id)->etc());
});

it('frames every page with the shop, its state and its unread messages', function (string $route) {
    $this->actingAs($this->account->owner)
        ->get(route($route, $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('website.id', $this->website->public_id)
            ->where('website.host', $this->website->host())
            ->where('website.status', 'active')
            ->where('website.unread_messages', 0)
            ->etc());
})->with([
    'websites.products.index', 'websites.orders.index',
    'websites.coupons.index', 'websites.settings.edit', 'websites.messages.index', 'websites.marketing.index',
]);

it('leads a partner from the Banij Link to the store\'s status: the link itself is staff\'s (2026-12-21)', function () {
    $this->actingAs($this->account->owner)
        ->get(route('websites.integration.show', $this->website->public_id))
        ->assertRedirect(route('websites.section', ['website' => $this->website->public_id, 'section' => 'storefront-update']));
});

it('tells a partner in one word whether the store is linked, and nothing technical (2026-12-21)', function (array $state, string $link) {
    $this->website->forceFill($state)->save();

    $this->actingAs($this->account->owner)
        ->get(route('websites.section', ['website' => $this->website->public_id, 'section' => 'storefront-update']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('websites/show')
            ->where('link.state', $link)
            ->where('link.label', __('website.partner_link.'.$link))
            ->has('store_version')
            ->missing('credentials')
            ->missing('webhook'));
})->with([
    'not set up yet' => [['api_connected_at' => null], 'setting_up'],
    'connected' => [['api_connected_at' => now(), 'connection_health' => 'degraded'], 'connected'],
    'failing' => [['api_connected_at' => now(), 'connection_health' => 'failing'], 'checking'],
]);

it('brings a partner back to the store\'s status after switching maintenance', function () {
    $this->actingAs($this->account->owner)
        ->put(route('websites.maintenance.update', $this->website->public_id), ['enabled' => true, 'message' => 'Back soon.'])
        ->assertRedirect(route('websites.section', ['website' => $this->website->public_id, 'section' => 'storefront-update']));
});

it('comes back to the part that was saved, and only to a name it knows the shape of', function (string $from, ?string $section) {
    $address = route('websites.settings.edit', $this->website->public_id);

    $this->actingAs($this->account->owner)
        ->from($address.$from)
        ->put(route('websites.settings.online-payment.update', $this->website->public_id), ['enabled' => '1'])
        ->assertRedirect($section === null
            ? route('websites.settings.edit', $this->website->public_id)
            : route('websites.settings.section', [$this->website->public_id, $section]));
})->with([
    'a part' => ['/checkout', 'checkout'],
    'a part, the older way' => ['?section=checkout', 'checkout'],
    'no part' => ['', null],
    'something else' => ['?section='.urlencode('https://evil.example/'), null],
]);

it('gives each part of a website\'s pages its own address, and moves the older ones there', function () {
    $id = $this->website->public_id;

    expect(route('websites.section', [$id, 'domain-and-hosting'], false))->toBe("/websites/{$id}/domain-and-hosting")
        ->and(route('websites.settings.section', [$id, 'design'], false))->toBe("/websites/{$id}/settings/design");

    $this->actingAs($this->account->owner)->get(route('websites.section', [$id, 'storefront-update']))->assertOk();
    $this->actingAs($this->account->owner)->get(route('websites.settings.section', [$id, 'checkout']))->assertOk();
    $this->actingAs($this->account->owner)->get("/websites/{$id}/settings/nonsense")->assertNotFound();

    $this->actingAs($this->account->owner)->get("/websites/{$id}?section=billing")
        ->assertRedirect(route('websites.section', [$id, 'domain-and-hosting']));
    $this->actingAs($this->account->owner)->get("/websites/{$id}?section=status")
        ->assertRedirect(route('websites.section', [$id, 'storefront-update']));
    $this->actingAs($this->account->owner)->get("/websites/{$id}/settings?section=design")
        ->assertRedirect(route('websites.settings.section', [$id, 'design']));
});

it('keeps the list of websites for an account still getting its first, where Manage website leads it', function () {
    $bare = websiteTestAccount();

    $this->actingAs($bare->owner)
        ->get(route('websites.go', 'manage'))
        ->assertRedirect(route('websites.index'));

    $this->actingAs($bare->owner)
        ->get(route('websites.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('websites/index', false));
});

it('keeps the bell\'s notifications beside the shop\'s own choice of customer messages', function () {
    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.edit', $this->website->public_id))
        ->assertInertia(fn (Assert $page) => $page
            // Shared with every page: a list. The top bar draws it.
            ->where('notifications', [])
            ->has('customer_notifications')
            ->etc());
});

/*
 * Manage website is the website's settings only (D68): products, coupons and
 * customer messages open from the main menu, and a website's orders open on
 * the main Orders page.
 */
describe('the main menu\'s way into a website\'s day-to-day pages', function () {
    it('opens Manage website, products, coupons and messages on the account\'s website', function (string $place, string $route) {
        $this->actingAs($this->account->owner)
            ->get(route('websites.go', $place))
            ->assertRedirect(route($route, $this->website->public_id));
    })->with([
        ['manage', 'websites.show'],
        ['products', 'websites.products.index'],
        ['coupons', 'websites.coupons.index'],
        ['messages', 'websites.messages.index'],
    ]);

    it('knows no other place, and sends an account without a website to its websites', function () {
        $this->actingAs($this->account->owner)->get('/websites/go/orders')->assertNotFound();

        $bare = websiteTestAccount();
        $this->actingAs($bare->owner)
            ->get(route('websites.go', 'products'))
            ->assertRedirect(route('websites.index'));
    });

    it('reopens the website last worked on, and never another account\'s', function () {
        $account = websiteTestAccount(2);
        Website::factory()->forAccount($account)->active()->create(['name' => 'Alpha']);
        $second = Website::factory()->forAccount($account)->active()->create(['name' => 'Beta']);
        $foreign = Website::factory()->forAccount(websiteTestAccount())->active()->create(['name' => 'Someone else']);

        // Opening a website's page notes it; the browser carries the note to the next visit.
        $this->actingAs($account->owner)
            ->get(route('websites.coupons.index', $second->public_id))
            ->assertOk()
            ->assertSessionHas(WebsiteShortcutController::LAST, $second->public_id);

        $this->actingAs($account->owner)
            ->withSession([WebsiteShortcutController::LAST => $second->public_id])
            ->get(route('websites.go', 'manage'))
            ->assertRedirect(route('websites.show', $second->public_id));

        // A website that is not the account's own is never opened from memory.
        $this->actingAs($account->owner)
            ->withSession([WebsiteShortcutController::LAST => $foreign->public_id])
            ->get(route('websites.go', 'products'))
            ->assertRedirect(route('websites.products.index', Website::query()->where('business_account_id', $account->id)->orderBy('name')->value('public_id')));
    });

    it('lets the page switch between the account\'s websites, and only its own', function () {
        $account = websiteTestAccount(2);
        $first = Website::factory()->forAccount($account)->active()->create(['name' => 'Alpha']);
        $second = Website::factory()->forAccount($account)->active()->create(['name' => 'Beta']);
        Website::factory()->forAccount(websiteTestAccount())->active()->create(['name' => 'Someone else']);

        $this->actingAs($account->owner)
            ->get(route('websites.products.index', $first->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('website_switcher', [
                    ['id' => $first->public_id, 'name' => 'Alpha', 'favicon_url' => null],
                    ['id' => $second->public_id, 'name' => 'Beta', 'favicon_url' => null],
                ])
                // websiteTestAccount(2) leaves no room for a third.
                ->has('website_can_add'));
    });

    it('opens a website\'s orders from the Orders list on the Orders page\'s own order view', function () {
        $order = unifiedOrdersWebsiteOrderFor($this->account, $this->website);

        $this->actingAs($this->account->owner)
            ->get(route('orders.storefront'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.href', route('store-orders.show', $order->public_id)));
    });
});

function unifiedOrdersWebsiteOrderFor(BusinessAccount $account, Website $website): Order
{
    $buyer = WebsiteCustomer::create([
        'website_id' => $website->id,
        'mobile' => '+88017'.random_int(10000000, 99999999),
        'name' => 'Ayesha Rahman',
    ]);

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'business_account_id' => $account->id,
        'website_id' => $website->id,
        'website_customer_id' => $buyer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'placed_by' => null,
        'cart_id' => null,
        'customer' => ['name' => 'Ayesha Rahman', 'mobile' => $buyer->mobile],
    ]);
}
