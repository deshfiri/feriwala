<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Order\Actions\ForgetUnfinishedOrders;
use App\Domain\Order\Actions\RemindShoppersByThemselves;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Models\ApiLog;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Notifications\Website\UnfinishedOrderReminder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/** D99: orders shoppers began at a shop's checkout and did not place. */
beforeEach(function () {
    partnerCheckoutWorld(withPartnerGateway: false);
    config(['inertia.ssr.enabled' => false]);
    $this->withoutVite();
    Notification::fake();
    $this->website->refresh();
    // The shop's own domain, the only address a link may point at (D125).
    WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'shop.test']);
    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::OrdersWrite, CredentialScope::CatalogRead]);
    // Two in the afternoon in Dhaka.
    $this->travelTo(CarbonImmutable::parse('2027-03-01 14:00', 'Asia/Dhaka'));
});

/** @param  array<string, mixed>  $more */
function unfinishedSay(array $more = []): TestResponse
{
    return storefrontCall(test()->credential, test()->secret, 'checkout/unfinished', [], 'POST', (string) json_encode([
        'reference' => str_repeat('a1', 20),
        'customer' => ['mobile' => '01712345678', 'name' => 'Karim'],
        'delivery' => ['line1' => 'House 12, Road 5'],
        'items' => [['sku' => test()->product->sku, 'quantity' => 2]],
        'resume_url' => unfinishedLink(),
        'locale' => 'bn',
        ...$more,
    ]), ['headers' => ['Content-Type' => 'application/json']]);
}

function unfinishedLink(): string
{
    return 'https://shop.test/c/Ab12Cd34Ef';
}

/** One whose shopper has left. */
function unfinishedLeft(array $more = []): UnfinishedOrder
{
    unfinishedSay($more)->assertStatus(202);
    test()->travel(31)->minutes();

    return UnfinishedOrder::query()->latest('id')->firstOrFail();
}

describe('what a shop passes on', function () {
    it('keeps it once for a basket, at Banij\'s own price, and loses nothing typed before', function () {
        unfinishedSay()->assertStatus(202)->assertJsonPath('data.kept', true);
        unfinishedSay(['customer' => ['mobile' => '+8801712345678'], 'delivery' => [], 'items' => [['sku' => $this->product->sku, 'quantity' => 3]]])->assertStatus(202);

        $kept = UnfinishedOrder::query()->sole();
        expect($kept)->mobile->toBe('+8801712345678')->name->toBe('Karim')->status->toBe(UnfinishedOrderStatus::Waiting)
            ->and($kept->shipping_address)->toBe(['line1' => 'House 12, Road 5'])
            ->and($kept->items[0]['quantity'])->toBe(3)
            ->and($kept->goods_total->toDecimal())->toBe('7800.00')
            ->and($kept->business_account_id)->toBe($this->account->id);
    });

    it('keeps one of a person, their latest basket', function () {
        unfinishedSay();
        unfinishedSay(['reference' => str_repeat('b2', 20)]);

        expect(UnfinishedOrder::query()->sole()->reference)->toBe(str_repeat('b2', 20));
    });

    it('keeps nothing for a shop that does not want it, and tells the shop so', function () {
        storefrontCall($this->credential, $this->secret, 'site')->assertJsonPath('data.checkout.unfinished_orders', true);
        $this->website->forceFill(['keeps_unfinished_orders' => false])->save();

        storefrontCall($this->credential, $this->secret, 'site')->assertJsonPath('data.checkout.unfinished_orders', false);
        unfinishedSay()->assertOk()->assertJsonPath('data.kept', false);
        expect(UnfinishedOrder::query()->count())->toBe(0);
    });

    it('refuses a number, a link or a product that is not right', function (array $more, string $code) {
        unfinishedSay($more)->assertUnprocessable()->assertJsonPath('error.code', $code);
        expect(UnfinishedOrder::query()->count())->toBe(0);
    })->with([
        'no such number' => [['customer' => ['mobile' => '12345']], 'invalid_mobile_number'],
        'another address' => [['resume_url' => 'https://elsewhere.example/c/x'], 'url_not_this_website'],
        'a short reference' => [['reference' => 'abc'], 'validation_failed'],
        'no goods' => [['items' => []], 'validation_failed'],
    ]);

    it('writes no name, number or link in the request log', function () {
        unfinishedSay();
        $kept = json_encode(ApiLog::query()->latest('id')->firstOrFail()->request_summary);

        expect($kept)->not->toContain('1712345678')->not->toContain('Ab12Cd34Ef')->not->toContain('House 12');
    });
});

describe('when they order after all', function () {
    it('forgets one who never left', function () {
        unfinishedSay();
        partnerCheckoutPlace('online', mobile: '+8801712345678');

        expect(UnfinishedOrder::query()->count())->toBe(0);
    });

    it('does not take what arrives a moment after the order for a new unfinished one', function () {
        unfinishedSay();
        partnerCheckoutPlace('online', mobile: '+8801712345678');

        unfinishedSay()->assertOk()->assertJsonPath('data.kept', false);
        expect(UnfinishedOrder::query()->count())->toBe(0);

        // Another basket, later, is one of its own.
        $this->travel(3)->minutes();
        unfinishedSay(['reference' => str_repeat('b2', 20)])->assertStatus(202);
    });

    it('shows one the shop had on its list as ordered, with the order', function () {
        $left = unfinishedLeft();
        $order = partnerCheckoutPlace('online', mobile: '+8801712345678');

        expect($left->refresh())->status->toBe(UnfinishedOrderStatus::Ordered)->order_id->toBe($order->id);
        // Said again late, it stays so.
        unfinishedSay()->assertJsonPath('data.kept', false);
        expect($left->refresh()->status)->toBe(UnfinishedOrderStatus::Ordered);
    });

    it('credits the one the shop followed up, not the new basket they ordered from', function () {
        $followed = unfinishedLeft();
        $this->actingAs($this->owner)->patch(route('store-orders.unfinished.follow', $followed->public_id), ['status' => 'contacted'])->assertSessionHasNoErrors();
        unfinishedSay(['reference' => str_repeat('b2', 20)]);
        partnerCheckoutPlace('online', mobile: '+8801712345678');

        expect(UnfinishedOrder::query()->sole())->id->toBe($followed->id)->status->toBe(UnfinishedOrderStatus::Ordered);
    });

    it('leaves another shopper alone', function () {
        $left = unfinishedLeft();
        partnerCheckoutPlace('online', mobile: '+8801798765432');

        expect($left->refresh()->status)->toBe(UnfinishedOrderStatus::Waiting);
    });
});

describe('the partner\'s list', function () {
    it('shows one once they have left, and what the shop gained', function () {
        unfinishedSay();
        $this->actingAs($this->owner)->get(route('store-orders.unfinished.index'))
            ->assertInertia(fn (Assert $page) => $page->component('store-orders/unfinished')->has('orders.data', 0)->where('figures.waiting', 0));

        $this->travel(31)->minutes();
        $this->get(route('store-orders.unfinished.index', ['search' => '01712345678']))->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 1)
            ->where('orders.data.0.name', 'Karim')
            ->where('orders.data.0.goods_total.amount', '5200.00')
            ->where('orders.data.0.items.0.label', $this->product->name)
            ->where('orders.data.0.whatsapp_url', fn (string $url) => str_starts_with($url, 'https://wa.me/8801712345678?text='))
            ->where('figures.waiting', 1));

        $order = partnerCheckoutPlace('online', mobile: '+8801712345678');
        $this->get(route('store-orders.unfinished.index', ['show' => 'ordered']))->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.order.id', $order->public_id)
            ->where('figures.ordered', 1)
            ->where('figures.ordered_total.amount', $order->total->toDecimal()));
    });

    it('finds one by the shopper\'s mobile however it is typed, or their names in any order', function () {
        unfinishedSay();
        unfinishedLeft(['reference' => str_repeat('c3', 20), 'customer' => ['mobile' => '01898765432', 'name' => 'Salma Akter']]);
        $this->actingAs($this->owner);

        foreach (['+880 1712-345678' => 'Karim', 'akter salma' => 'Salma Akter'] as $search => $name) {
            $this->get(route('store-orders.unfinished.index', ['search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.name', $name));
        }
    });

    it('starts the order form from it', function () {
        $left = unfinishedLeft();

        $this->actingAs($this->owner)->get(route('store-orders.create', ['unfinished' => $left->public_id]))->assertInertia(fn (Assert $page) => $page
            ->where('prefill.storefront', $this->website->public_id)
            ->where('prefill.customer_name', 'Karim')
            ->where('prefill.customer_phone', '+8801712345678')
            ->where('prefill.address.line1', 'House 12, Road 5')
            ->where('prefill.items.0.sku', $this->product->sku)
            ->where('prefill.from_reference', null));
    });

    it('puts one aside and takes it back, audited', function () {
        $left = unfinishedLeft();
        $url = route('store-orders.unfinished.follow', $left->public_id);

        $this->actingAs($this->owner)->patch($url, ['status' => 'dismissed'])->assertSessionHasNoErrors();
        expect($left->refresh()->status)->toBe(UnfinishedOrderStatus::Dismissed);
        $this->patch($url, ['status' => 'contacted'])->assertSessionHasNoErrors();
        $this->patch($url, ['status' => 'ordered'])->assertSessionHasErrors('status');

        expect($left->refresh()->status)->toBe(UnfinishedOrderStatus::Contacted)
            ->and(AuditLog::query()->where('action', 'order.unfinished_followed')->count())->toBe(2);
    });

    it('is only ever this partner\'s', function () {
        $left = unfinishedLeft();
        $other = websiteTestAccount();
        Website::factory()->forAccount($other)->active()->create();

        $this->actingAs($other->owner);
        $this->get(route('store-orders.unfinished.index'))->assertInertia(fn (Assert $page) => $page->has('orders.data', 0)->has('storefronts', 1));
        $this->patch(route('store-orders.unfinished.follow', $left->public_id), ['status' => 'dismissed'])->assertNotFound();
        $this->post(route('store-orders.unfinished.remind', $left->public_id))->assertNotFound();
        $this->put(route('store-orders.unfinished.settings'), ['storefronts' => [['id' => $this->website->public_id, 'keeps' => false, 'reminds' => false]]])->assertSessionHasErrors('storefronts.0.id');
        $this->get(route('store-orders.create', ['unfinished' => $left->public_id]))->assertInertia(fn (Assert $page) => $page->where('prefill', null));

        expect($left->refresh()->status)->toBe(UnfinishedOrderStatus::Waiting)->and($this->website->refresh()->keeps_unfinished_orders)->toBeTrue();
    });
});

describe('the SMS', function () {
    it('goes when the partner says so, with the link, in the shopper\'s language, paid by the shop', function () {
        $left = unfinishedLeft();
        $this->actingAs($this->owner)->post(route('store-orders.unfinished.remind', $left->public_id))->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(UnfinishedOrderReminder::class, function (UnfinishedOrderReminder $sent, array $channels, object $to) {
            return $to->routes['sms'] === '+8801712345678'
                && $sent->smsBilling() === ['business_account_id' => $this->account->id, 'website_id' => $this->website->id]
                && str_contains($sent->toSms($to)->body, unfinishedLink())
                && str_contains($sent->toSms($to)->body, 'কার্ট');
        });
        expect($left->refresh())->status->toBe(UnfinishedOrderStatus::Contacted)->sms_count->toBe(1)->sms_by_itself->toBeFalse()
            ->and(AuditLog::query()->where('action', 'order.unfinished_reminded')->count())->toBe(1);
    });

    it('is held to three, ten minutes apart, and never to one still there or finished', function () {
        unfinishedSay();
        $kept = UnfinishedOrder::query()->sole();
        $send = fn () => $this->actingAs($this->owner)->post(route('store-orders.unfinished.remind', $kept->public_id));
        // Still at the checkout: not on the list yet.
        $send()->assertNotFound();

        $this->travel(31)->minutes();
        $send()->assertSessionHasNoErrors();
        $send()->assertSessionHasErrors('unfinished');
        $this->travel(11)->minutes();
        $send()->assertSessionHasNoErrors();
        $this->travel(11)->minutes();
        $send()->assertSessionHasNoErrors();
        $this->travel(11)->minutes();
        $send()->assertSessionHasErrors('unfinished');

        Notification::assertSentOnDemandTimes(UnfinishedOrderReminder::class, 3);
    });

    it('does not go while Banij has these SMS switched off', function () {
        $left = unfinishedLeft();
        app(SmsEventSwitch::class)->set(SmsEvent::UnfinishedOrderReminder->value, false);

        $this->actingAs($this->owner)->post(route('store-orders.unfinished.remind', $left->public_id))->assertSessionHasErrors('unfinished');
        Notification::assertNothingSent();
    });

    it('goes by itself once, only for a shop that switched it on', function () {
        $left = unfinishedLeft();
        $go = fn () => app(RemindShoppersByThemselves::class)->handle();
        expect($go())->toBe(0);

        $this->actingAs($this->owner)->put(route('store-orders.unfinished.settings'), ['storefronts' => [['id' => $this->website->public_id, 'keeps' => true, 'reminds' => true]]])->assertSessionHasNoErrors();
        expect($go())->toBe(1)->and($go())->toBe(0)
            ->and($left->refresh())->sms_by_itself->toBeTrue()->status->toBe(UnfinishedOrderStatus::Contacted)
            ->and(AuditLog::query()->where('action', 'website.unfinished_orders_changed')->count())->toBe(1);

        // The same number again within the week has had its one.
        unfinishedLeft(['reference' => str_repeat('b2', 20)]);
        expect($go())->toBe(0);
    });

    it('waits for the morning, and lets go of one who left long ago', function () {
        $this->website->forceFill(['reminds_unfinished_orders' => true])->save();
        $go = fn () => app(RemindShoppersByThemselves::class)->handle();

        $this->travelTo(CarbonImmutable::parse('2027-03-01 22:30', 'Asia/Dhaka'));
        unfinishedLeft();
        expect($go())->toBe(0);
        $this->travelTo(CarbonImmutable::parse('2027-03-02 09:05', 'Asia/Dhaka'));
        expect($go())->toBe(1);

        unfinishedSay(['reference' => str_repeat('c3', 20), 'customer' => ['mobile' => '01812345678']]);
        $this->travel(25)->hours();
        expect($go())->toBe(0);
    });

    it('needs unfinished orders kept to go by itself', function () {
        $this->actingAs($this->owner)->put(route('store-orders.unfinished.settings'), ['storefronts' => [['id' => $this->website->public_id, 'keeps' => false, 'reminds' => true]]]);

        expect($this->website->refresh())->keeps_unfinished_orders->toBeFalse()->reminds_unfinished_orders->toBeFalse();
    });
});

it('forgets a shopper 30 days after they left, whatever came of it', function () {
    $left = unfinishedLeft();
    partnerCheckoutPlace('online', mobile: '+8801712345678');

    $this->travel(29)->days();
    expect(app(ForgetUnfinishedOrders::class)->handle())->toBe(0);
    $this->travel(2)->days();
    expect(app(ForgetUnfinishedOrders::class)->handle())->toBe(1)
        ->and(UnfinishedOrder::query()->whereKey($left->id)->exists())->toBeFalse()
        ->and(Order::query()->count())->toBe(1);
});
