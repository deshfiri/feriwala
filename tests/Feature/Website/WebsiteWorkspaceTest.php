<?php

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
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

it('opens a website with how the shop is doing', function () {
    $this->actingAs($this->account->owner)
        ->get(route('websites.show', $this->website->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('figures', ['products' => 0, 'orders' => 0, 'open_orders' => 0, 'coupons' => 0]));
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
    'websites.show', 'websites.products.index', 'websites.orders.index',
    'websites.coupons.index', 'websites.settings.edit', 'websites.messages.index', 'websites.marketing.index',
    'websites.integration.show',
]);

it('comes back to the part that was saved, and only to a name it knows the shape of', function (?string $section, array $query) {
    $address = route('websites.settings.edit', $this->website->public_id);

    $this->actingAs($this->account->owner)
        ->from($section === null ? $address : $address.'?section='.$section)
        ->put(route('websites.settings.online-payment.update', $this->website->public_id), ['enabled' => '1'])
        ->assertRedirect(route('websites.settings.edit', ['website' => $this->website->public_id, ...$query]));
})->with([
    'a part' => ['checkout', ['section' => 'checkout']],
    'no part' => [null, []],
    'something else' => [urlencode('https://evil.example/'), []],
]);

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
    it('opens products, coupons and messages on the account\'s website', function (string $place, string $route) {
        $this->actingAs($this->account->owner)
            ->get(route('websites.go', $place))
            ->assertRedirect(route($route, $this->website->public_id));
    })->with([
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

    it('lets the page switch between the account\'s websites, and only its own', function () {
        $account = websiteTestAccount(2);
        $first = Website::factory()->forAccount($account)->active()->create(['name' => 'Alpha']);
        $second = Website::factory()->forAccount($account)->active()->create(['name' => 'Beta']);
        Website::factory()->forAccount(websiteTestAccount())->active()->create(['name' => 'Someone else']);

        $this->actingAs($account->owner)
            ->get(route('websites.products.index', $first->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('website_switcher', [
                    ['id' => $first->public_id, 'name' => 'Alpha'],
                    ['id' => $second->public_id, 'name' => 'Beta'],
                ]));
    });

    it('opens a website\'s orders from the Orders list on the Orders page\'s own order view', function () {
        $order = unifiedOrdersWebsiteOrderFor($this->account, $this->website);

        $this->actingAs($this->account->owner)
            ->get(route('orders.index', ['section' => 'store']))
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
