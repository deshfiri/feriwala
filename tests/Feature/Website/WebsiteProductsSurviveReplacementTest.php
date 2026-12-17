<?php

use App\Console\Commands\StrandedWebsiteProductsCommand;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Actions\SetWebsiteProductPublication;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Jobs\CarryOverReplacedWebsiteProducts;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A partner's products outlive the website they were on (2026-12-18).
 *
 * A partner closed a website and opened another: the new one started empty,
 * and the 195 products still published on the closed one went on counting
 * towards the limit, so nothing could be published on the new one either.
 */
beforeEach(function () {
    $this->account = websiteTestAccount(limit: 2, extra: [
        PackageFeature::DropshippingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => '2',
    ]);
    $this->closed = Website::factory()->forAccount($this->account)->active()->create();
});

/**
 * A selection on the website, with the account owning units of it.
 */
function survivingTestSelection(Website $website, string $price = '3100.00', WebsiteProductStatus $status = WebsiteProductStatus::Published, int $units = 10, ?WebsiteProduct $of = null): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => $of?->product_id ?? websiteTestProduct()->id,
        'status' => $status,
        'sync_status' => WebsiteSyncStatus::Synced,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => $status === WebsiteProductStatus::Published ? now() : null,
        'marketing_description' => 'Hand-stitched.',
    ]);

    if ($units > 0 && $of === null) {
        websiteTestOwnsSelection($selection, $units);
    }

    return $selection;
}

function survivingTestClose(Website $website): void
{
    $website->forceFill(['status' => WebsiteStatus::Closed, 'closed_at' => now()])->save();
}

describe('the publishing limit', function () {
    it('no longer counts what a closed website had published', function () {
        survivingTestSelection($this->closed);
        survivingTestSelection($this->closed);
        survivingTestClose($this->closed);

        $replacement = Website::factory()->forAccount($this->account)->active()->create();
        $selection = survivingTestSelection($replacement, status: WebsiteProductStatus::Selected);

        $published = app(SetWebsiteProductPublication::class)->publish($selection, $this->account->owner);

        expect($published->status)->toBe(WebsiteProductStatus::Published)
            ->and(WebsiteProduct::query()->forAccount($this->account)->countingTowardPublishLimit()->count())->toBe(1);

        // The screen says the same number the action counts.
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.websites.products.index', $replacement->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('publishing.used', 1)->where('publishing.remaining', 1));
    });

    it('still counts an open website\'s products', function () {
        survivingTestSelection($this->closed);
        survivingTestSelection($this->closed);
        $other = Website::factory()->forAccount($this->account)->active()->create();
        $selection = survivingTestSelection($other, status: WebsiteProductStatus::Selected);

        expect(fn () => app(SetWebsiteProductPublication::class)->publish($selection, $this->account->owner))
            ->toThrow(WebsiteRefused::class);
    });
});

describe('the website that takes a closed one\'s place', function () {
    it('gets what the closed one had on sale, at the partner\'s own prices, and the closed one is left as it was', function () {
        $first = survivingTestSelection($this->closed, '3100.00');
        $second = survivingTestSelection($this->closed, '2900.00');
        survivingTestSelection($this->closed, '2800.00', WebsiteProductStatus::Selected);
        survivingTestClose($this->closed);
        $before = WebsiteProduct::query()->where('website_id', $this->closed->id)->get()->map->getAttributes()->all();

        $replacement = Website::factory()->forAccount($this->account)->active()->create(['replaces_website_id' => $this->closed->id]);

        CarryOverReplacedWebsiteProducts::dispatchSync($replacement->id);

        $carried = WebsiteProduct::query()->where('website_id', $replacement->id)->orderBy('id')->get();

        expect($carried)->toHaveCount(2)
            ->and($carried->pluck('product_id')->all())->toBe([$first->product_id, $second->product_id])
            ->and($carried->pluck('status')->unique()->all())->toBe([WebsiteProductStatus::Published])
            ->and($carried->map(fn (WebsiteProduct $selection) => $selection->price->toDecimal())->all())->toBe(['3100.00', '2900.00'])
            ->and($carried->first()->marketing_description)->toBe('Hand-stitched.')
            ->and(WebsiteProduct::query()->where('website_id', $this->closed->id)->get()->map->getAttributes()->all())->toEqual($before)
            ->and(AuditLog::query()->where('action', 'website.products_carried_over')->where('auditable_id', $replacement->id)->exists())->toBeTrue();
    });

    it('leaves one it may not publish chosen with the reason, and one already there as it is', function () {
        $sold = survivingTestSelection($this->closed, units: 0);
        $kept = survivingTestSelection($this->closed);
        survivingTestClose($this->closed);

        $replacement = Website::factory()->forAccount($this->account)->active()->create(['replaces_website_id' => $this->closed->id]);
        $own = survivingTestSelection($replacement, '3900.00', WebsiteProductStatus::Selected, of: $kept);

        $outcomes = app(CarryOverWebsiteProducts::class)->handle($this->closed, $replacement);

        expect(array_column($outcomes, 'outcome'))->toBe([CarryOverWebsiteProducts::CHOSEN, CarryOverWebsiteProducts::ALREADY_THERE])
            ->and($outcomes[0]['reason'])->not->toBeNull()
            ->and(WebsiteProduct::query()->where('website_id', $replacement->id)->where('product_id', $sold->product_id)->sole()->status)->toBe(WebsiteProductStatus::Selected)
            ->and($own->refresh()->price->toDecimal())->toBe('3900.00')
            ->and($own->status)->toBe(WebsiteProductStatus::Selected);

        // Again: nothing added twice.
        app(CarryOverWebsiteProducts::class)->handle($this->closed, $replacement);
        expect(WebsiteProduct::query()->where('website_id', $replacement->id)->count())->toBe(2);
    });

    it('never puts back a product the partner deleted from the new website', function () {
        $old = survivingTestSelection($this->closed);
        survivingTestClose($this->closed);

        $replacement = Website::factory()->forAccount($this->account)->active()->create(['replaces_website_id' => $this->closed->id]);
        survivingTestSelection($replacement, status: WebsiteProductStatus::Selected, of: $old)->delete();

        $outcomes = app(CarryOverWebsiteProducts::class)->handle($this->closed, $replacement);

        expect(array_column($outcomes, 'outcome'))->toBe([CarryOverWebsiteProducts::ALREADY_THERE])
            ->and(WebsiteProduct::query()->where('website_id', $replacement->id)->exists())->toBeFalse();
    });

    it('carries a large shop over in parts, one job after another', function () {
        survivingTestClose($this->closed);
        $replacement = Website::factory()->forAccount($this->account)->active()->create(['replaces_website_id' => $this->closed->id]);
        $rows = range(900001, 900120);

        Queue::fake();
        (new CarryOverReplacedWebsiteProducts($replacement->id, $rows))->handle(app(CarryOverWebsiteProducts::class));

        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, 1);
        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, fn (CarryOverReplacedWebsiteProducts $job) => $job->websiteId === $replacement->id
            && $job->rows === array_slice($rows, CarryOverReplacedWebsiteProducts::AT_A_TIME));
    });

    it('carries nothing from a website that is not closed, or another account\'s', function () {
        survivingTestSelection($this->closed);
        $other = Website::factory()->forAccount($this->account)->active()->create();

        expect(app(CarryOverWebsiteProducts::class)->handle($this->closed, $other))->toBe([]);

        survivingTestClose($this->closed);
        $stranger = Website::factory()->forAccount(websiteTestAccount())->active()->create();

        expect(app(CarryOverWebsiteProducts::class)->handle($this->closed, $stranger))->toBe([])
            ->and(WebsiteProduct::query()->where('website_id', $stranger->id)->exists())->toBeFalse();
    });
});

describe('websites:stranded-products', function () {
    beforeEach(function () {
        $this->selection = survivingTestSelection($this->closed);
        survivingTestClose($this->closed);
        $this->replacement = Website::factory()->forAccount($this->account)->active()->create();

        app(RecordAuditLog::class)->handle(new AuditEntry(
            action: 'website.allocation_reused',
            actorType: 'system',
            before: ['website_id' => $this->closed->id],
            after: ['website_id' => $this->replacement->id, 'slot' => 1],
            module: 'website',
        ));

        $this->repairs = fn () => glob(storage_path('app/repairs/stranded-products-*.json')) ?: [];
        foreach (($this->repairs)() as $file) {
            unlink($file);
        }
    });

    afterEach(function () {
        foreach (($this->repairs)() as $file) {
            unlink($file);
        }
    });

    it('reports products left on a closed website and where they belong, and changes nothing', function () {
        $this->artisan('websites:stranded-products')
            ->expectsOutputToContain('1 closed website(s) with products left on sale; 1 can be put back. Nothing was changed.')
            ->expectsOutputToContain('--website='.$this->replacement->public_id)
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->replacement->id)->exists())->toBeFalse();
    });

    it('never names a shop that was already open when the other one closed', function () {
        // Two shops side by side, then one closed: the other is not its replacement.
        $account = websiteTestAccount(limit: 2, extra: [PackageFeature::DropshippingEnabled->value => '1']);
        $open = Website::factory()->forAccount($account)->active()->create(['created_at' => now()->subYear()]);
        $closed = Website::factory()->forAccount($account)->active()->create(['created_at' => now()->subYear()]);
        survivingTestSelection($closed);
        survivingTestClose($closed);

        expect(StrandedWebsiteProductsCommand::replacementFor($closed))->toBeNull();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--website' => [$open->public_id]])
            ->expectsOutputToContain('no open website that took a closed one\'s place. Left as it was.')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $open->id)->exists())->toBeFalse();
    });

    it('brings together what several closed shops had, the last one closed first', function () {
        // An earlier shop, replaced by the one closed since: the account's only
        // open shop was opened after both.
        $earlier = Website::factory()->forAccount($this->account)->active()->create();
        $shared = survivingTestSelection($earlier, '2200.00', of: $this->selection);
        $alone = survivingTestSelection($earlier, '2300.00');
        $earlier->forceFill(['status' => WebsiteStatus::Closed, 'closed_at' => now()->subMonth()])->save();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--website' => [$this->replacement->public_id]])->assertSuccessful();

        $prices = WebsiteProduct::query()->where('website_id', $this->replacement->id)->get()
            ->mapWithKeys(fn (WebsiteProduct $selection) => [$selection->product_id => $selection->price?->toDecimal()]);

        expect($prices->all())->toEqual([$shared->product_id => '3100.00', $alone->product_id => '2300.00']);
    });

    it('puts them back on the named website only, once', function () {
        $this->artisan('websites:stranded-products', ['--apply' => true])->assertFailed();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--website' => [$this->replacement->public_id]])
            ->expectsOutputToContain('1 published, 0 chosen but not published, 0 already there, 0 refused.')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->replacement->id)->sole()->product_id)->toBe($this->selection->product_id)
            ->and(($this->repairs)())->toHaveCount(1);

        $this->artisan('websites:stranded-products', ['--apply' => true, '--website' => [$this->replacement->public_id]])
            ->expectsOutputToContain('0 published, 0 chosen but not published, 1 already there, 0 refused.')
            ->assertSuccessful();
    });
});
