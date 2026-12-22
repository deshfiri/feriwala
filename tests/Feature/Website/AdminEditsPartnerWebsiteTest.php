<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Enums\WebsiteTheme;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Platform staff standing in for a partner on that partner's own storefront.
 *
 * An administrator who stands a website up for a partner can change what the
 * partner could change — settings, products, categories — and see its orders.
 * It is the partner's own controllers behind `admin.*` routes, so the rules are
 * the partner's rules; these assert the doors, not the rules behind them.
 * Spending the partner's wallet is deliberately not among the doors.
 */
/**
 * An order the website took, with everything the database requires of one: its
 * customer, its payment and the storefront's own reference.
 */
function adminWebsiteTestOrder(Website $website): Order
{
    $payment = Payment::create([
        'business_account_id' => $website->business_account_id,
        'purpose' => PaymentPurpose::WebsiteOrder,
        'status' => PaymentStatus::Pending,
        'gateway' => null,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('1000.00'),
    ]);

    $buyer = WebsiteCustomer::create([
        'website_id' => $website->id,
        'mobile' => '+88017'.random_int(10000000, 99999999),
        'name' => 'Ayesha Rahman',
    ]);

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'website_id' => $website->id,
        'website_customer_id' => $buyer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(10)),
        'placed_by' => null,
        'cart_id' => null,
        'business_account_id' => $website->business_account_id,
        'payment_id' => $payment->id,
        'status' => OrderStatus::CustomerVerificationPending,
        'placed_at' => now()->subDay(),
    ]);
}

beforeEach(function () {
    Storage::fake('public');
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::ProductPublishLimit->value => '5',
        PackageFeature::PartnerSellingEnabled->value => '1',
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    $this->product = websiteTestProduct(['name' => 'Cotton panjabi']);
    websiteTestPurchase($this->account, $this->product);

    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

describe('storefront settings', function () {
    it('opens on the admin side and tells the page so', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.websites.settings.edit', $this->website->public_id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('websites/settings')
                ->where('scope', 'admin')
                ->where('website.id', $this->website->public_id));
    });

    it('saves a partner\'s name and branding, and lands back on the admin page', function () {
        $this->actingAs($this->admin)
            ->put(route('admin.websites.settings.update', $this->website->public_id), [
                'name' => 'Nasrin Fashion House',
                'tagline' => 'Everyday cotton, delivered',
                'theme' => WebsiteTheme::Modern->value,
                'primary_color' => '#0b0b0b',
                'secondary_color' => '#ff6600',
            ])
            ->assertRedirect(route('admin.websites.settings.edit', $this->website->public_id));

        expect($this->website->refresh()->name)->toBe('Nasrin Fashion House');
    });

    it('holds an administrator to the same validation as the partner', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.websites.settings.edit', $this->website->public_id))
            ->put(route('admin.websites.settings.update', $this->website->public_id), [
                'name' => 'Nasrin Fashion',
                'theme' => WebsiteTheme::Classic->value,
                'primary_color' => 'orange',
                'secondary_color' => '#ff6600',
            ])
            ->assertSessionHasErrors('primary_color');
    });

    it('turns the SMS confirmation on and off for the partner', function () {
        $this->actingAs($this->admin)
            ->put(route('admin.websites.settings.sms-verification.update', $this->website->public_id), ['enabled' => 0])
            ->assertRedirect(route('admin.websites.settings.edit', $this->website->public_id));

        expect($this->website->refresh()->sms_verification_enabled)->toBeFalse();
    });

    it('leaves the partner\'s own page on the partner\'s side', function () {
        $this->actingAs($this->account->owner)
            ->get(route('websites.settings.edit', $this->website->public_id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('scope', 'partner'));
    });
});

describe('products', function () {
    it('lists what the partner could choose, the whole catalogue, before anything is typed', function () {
        websiteTestProduct(['name' => 'Cotton lungi']);

        $this->actingAs($this->admin)
            ->getJson(route('admin.websites.products.available', $this->website->public_id))
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Cotton lungi', 'Cotton panjabi'])
            ->assertJsonPath('data.*.selected', [false, false])
            ->assertJsonPath('has_more', false);
    });

    it('narrows the list by name or BPC, and reads a % as a %', function () {
        $lungi = websiteTestProduct(['name' => 'Silk lungi']);

        $names = fn (string $term) => $this->actingAs($this->admin)
            ->getJson(route('admin.websites.products.available', [$this->website->public_id, 'q' => $term]))
            ->assertOk()
            ->json('data.*.name');

        expect($names('COTTON'))->toBe(['Cotton panjabi'])
            ->and($names((string) $lungi->sku))->toBe(['Silk lungi'])
            ->and($names('lungee'))->toBe(['Silk lungi'])
            ->and($names('লুঙ্গি'))->toBe(['Silk lungi'])
            ->and($names('%'))->toBe([]);
    });

    it('puts what is already sold last, and never skips a product when some are added between pages', function () {
        foreach (range(1, 24) as $number) {
            websiteTestProduct(['name' => sprintf('Attar %02d', $number)]);
        }

        // Named to come first, but already on the storefront.
        $sold = websiteTestProduct(['name' => 'Aam sold']);
        $add = fn (string $product) => $this->actingAs($this->admin)
            ->post(route('admin.websites.products.store', $this->website->public_id), ['product' => $product])
            ->assertSessionHasNoErrors();
        $add($sold->public_id);

        $page = fn (int $number, array $added = []) => $this->actingAs($this->admin)
            ->getJson(route('admin.websites.products.available', [$this->website->public_id, 'page' => $number, 'added' => $added]))
            ->assertOk();

        $first = $page(1)->assertJsonCount(20, 'data')->assertJsonPath('has_more', true);
        $added = array_slice($first->json('data.*.id'), 0, 3);
        array_map($add, $added);

        $second = $page(2, $added)->assertJsonPath('has_more', false);

        expect([...$first->json('data.*.name'), ...$second->json('data.*.name')])->toBe([
            ...array_map(fn (int $number) => sprintf('Attar %02d', $number), range(1, 24)),
            'Cotton panjabi',
            'Aam sold',
        ])->and($second->json('data.5.selected'))->toBeTrue();
    });

    it('adds a product to the partner\'s storefront, edits the selection and removes it', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.websites.products.store', $this->website->public_id), ['product' => $this->product->public_id])
            ->assertSessionHasNoErrors();

        $selection = WebsiteProduct::query()->where('website_id', $this->website->id)->firstOrFail();

        $this->actingAs($this->admin)
            ->getJson(route('admin.websites.products.available', [$this->website->public_id, 'q' => 'Cotton']))
            ->assertJsonPath('data.0.selected', true);

        $this->actingAs($this->admin)
            ->patch(route('admin.websites.products.update', [$this->website->public_id, $selection->public_id]), [
                'display_order' => 7,
                'is_featured' => true,
            ])
            ->assertSessionHasNoErrors();

        expect($selection->refresh()->display_order)->toBe(7)
            ->and($selection->is_featured)->toBeTrue();

        $this->actingAs($this->admin)
            ->delete(route('admin.websites.products.destroy', [$this->website->public_id, $selection->public_id]))
            ->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('website_id', $this->website->id)->count())->toBe(0);
    });

    it('tells the partner a product was added, and leaves that to the panel for staff', function () {
        $product = ['product' => $this->product->public_id];

        $this->actingAs($this->admin)
            ->post(route('admin.websites.products.store', $this->website->public_id), $product)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlashMissing('toast');

        $this->actingAs($this->account->owner)
            ->post(route('websites.products.store', $this->website->public_id), ['product' => websiteTestProduct()->public_id])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.type', 'success');
    });

    it('adds a product the partner never bought, as the partner could', function () {
        $unbought = websiteTestProduct();

        $this->actingAs($this->admin)
            ->from(route('admin.websites.products.index', $this->website->public_id))
            ->post(route('admin.websites.products.store', $this->website->public_id), ['product' => $unbought->public_id])
            ->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('product_id', $unbought->id)->count())->toBe(1);
    });
});

describe('orders', function () {
    it('opens the platform order list filtered to this one website', function () {
        $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();

        $mine = adminWebsiteTestOrder($this->website);
        adminWebsiteTestOrder($other);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.index', ['website' => $this->website->public_id, 'source' => 'website']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $mine->public_id)
                ->where('filters.website', $this->website->public_id));
    });

    it('has no link to orders on the Banij Link, nor for staff who may not see them (owner, 2026-12-21)', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.websites.integration.show', $this->website->public_id))
            ->assertInertia(fn ($page) => $page
                ->where('can.administer', true)
                ->missing('can.view_orders'));

        $viewer = User::factory()->staff()->create();
        $viewer->givePermissionTo('website.view');

        $this->actingAs($viewer)
            ->get(route('admin.websites.section', ['website' => $this->website->public_id, 'section' => 'status-and-history']))
            ->assertInertia(fn ($page) => $page
                ->component('admin/websites/show')
                ->where('can.view_orders', false));
    });
});

describe('who gets in', function () {
    it('refuses a partner on every admin storefront route, even their own website', function () {
        $owner = $this->account->owner;
        $id = $this->website->public_id;

        $this->actingAs($owner)->get(route('admin.websites.settings.edit', $id))->assertForbidden();
        $this->actingAs($owner)->getJson(route('admin.websites.products.available', $id))->assertForbidden();
        $this->actingAs($owner)->get(route('admin.websites.products.index', $id))->assertForbidden();
        $this->actingAs($owner)->put(route('admin.websites.settings.update', $id), ['name' => 'Hijacked'])->assertForbidden();

        expect($this->website->refresh()->name)->not->toBe('Hijacked');
    });

    it('refuses staff who can look at a website but not administer it', function () {
        $viewer = User::factory()->staff()->create();
        $viewer->givePermissionTo('website.view');
        $id = $this->website->public_id;

        $this->actingAs($viewer)->get(route('admin.websites.settings.edit', $id))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.websites.products.index', $id))->assertForbidden();
    });

    it('answers 404 for a website that does not exist rather than confirming anything', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.websites.settings.edit', '01HZZZZZZZZZZZZZZZZZZZZZZZ'))
            ->assertNotFound();
    });

    it('still keeps the partner\'s wallet out of reach: paying is the partner\'s own act', function () {
        expect(Gate::forUser($this->admin)->denies('pay', $this->website))->toBeTrue()
            ->and(Gate::forUser($this->account->owner)->allows('pay', $this->website))->toBeTrue();
    });
});
