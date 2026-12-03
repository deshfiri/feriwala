<?php

use App\Domain\Website\Models\Website;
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
