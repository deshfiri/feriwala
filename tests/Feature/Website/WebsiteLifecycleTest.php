<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Actions\SweepWebsiteLifecycle;
use App\Domain\Website\Enums\WebsiteServiceStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCharge;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteHosting;
use App\Notifications\Website\WebsiteNeedsAttention;
use App\Notifications\Website\WebsiteRenewalDue;
use App\Notifications\Website\WebsiteStatusChanged;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;

/**
 * The website clock, and the moves a person makes by hand (§16.4, §24.3, P5-9, P5-11, P5-15).
 *
 * Nothing here happens because somebody clicked something: a package lapses, a
 * domain reaches its last month, a balance falls below what was agreed. The
 * tests hold the sweep to doing each of those once, and to leaving alone what is
 * not its business.
 */
beforeEach(function () {
    Notification::fake();

    websiteTestFee(FeeType::WebsiteSetup, 500000);
    websiteTestFee(FeeType::WebsiteDomain, 150000);
    websiteTestFee(FeeType::WebsiteHosting, 200000);
});

describe('the lifecycle sweep', function () {
    it('gives a lapsed package its grace period, then expires it', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->active()->create();

        // The subscription lapses: the website is live, and the package that
        // entitled it is not.
        $account->currentPackage()->update(['status' => UserPackageStatus::Expired]);

        $counts = app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::GracePeriod)
            ->and($website->grace_ends_at)->not->toBeNull()
            ->and($counts['grace'])->toBe(1);

        // Still inside the grace period: nothing more happens.
        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::GracePeriod);

        $this->travel(8)->days();

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::PackageExpired);

        Notification::assertSentTo($account->owner, WebsiteStatusChanged::class);
    });

    it('brings a website back when the package entitles it again', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->create([
            'status' => WebsiteStatus::PackageExpired,
        ]);

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::Active);
    });

    it('flags a wallet that no longer holds what the account agreed to', function () {
        $account = websiteTestAccount();
        $wallet = websiteTestWallet($account, '5000.00');

        // §24 asks for both at once: a deposit to keep and a balance to
        // maintain. Half of it is not meeting it.
        $wallet->forceFill([
            'required_deposit' => Money::fromDecimal('5000.00', Currency::BDT),
            'minimum_balance' => Money::fromDecimal('5000.00', Currency::BDT),
        ])->save();

        $website = Website::factory()->forAccount($account)->active()->create();

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::LowWalletBalance);

        // Money arrives through the ledger, and the flag clears on the next pass.
        app(WalletService::class)->credit(
            $wallet->refresh(),
            LedgerTransactionType::TopUpCredit,
            Money::fromDecimal('5000.00', Currency::BDT),
            new PostingContext(source: 'test', description: 'Top up'),
        );

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::Active);
    });

    it('says a domain is falling due, and warns once per stage', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->active()->create();

        $domain = WebsiteDomain::factory()->expiringIn(20)->create([
            'website_id' => $website->id,
        ]);

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::DomainRenewalPending)
            ->and($domain->refresh()->reminder_stage)->toBe(30);

        // A daily sweep must not send the same warning every day.
        app(SweepWebsiteLifecycle::class)->handle();

        Notification::assertSentToTimes($account->owner, WebsiteRenewalDue::class, 1);

        // Closer in, the next stage is a fresh warning.
        $this->travel(10)->days();

        app(SweepWebsiteLifecycle::class)->handle();

        Notification::assertSentToTimes($account->owner, WebsiteRenewalDue::class, 2);
        expect($domain->refresh()->reminder_stage)->toBe(14);
    });

    it('keeps a website online, flagged, when its hosting term runs out, and tells staff (2026-12-18)', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->active()->create();

        $hosting = WebsiteHosting::factory()->create([
            'website_id' => $website->id,
            'expires_at' => now()->subDay(),
        ]);

        app(SweepWebsiteLifecycle::class)->handle();

        expect($hosting->refresh()->status)->toBe(WebsiteServiceStatus::Expired)
            ->and($website->refresh()->status)->toBe(WebsiteStatus::HostingRenewalPending)
            ->and($website->status->isLive())->toBeTrue()
            ->and($website->statusHistory()->reorder()->latest('id')->value('reason'))->toBe('hosting_ended');

        Notification::assertSentTo($staff, WebsiteNeedsAttention::class, fn (WebsiteNeedsAttention $notification) => $notification->reason === 'term_ended'
            && $notification->details === ['service' => 'hosting']);

        // The next day's pass changes nothing and tells nobody again.
        $this->travel(1)->days();
        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::HostingRenewalPending);
        Notification::assertSentToTimes($staff, WebsiteNeedsAttention::class, 1);
    });

    it('leaves a closed website alone', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->create([
            'status' => WebsiteStatus::Closed,
            'closed_at' => now(),
        ]);

        $account->currentPackage()->update(['status' => UserPackageStatus::Expired]);

        app(SweepWebsiteLifecycle::class)->handle();

        expect($website->refresh()->status)->toBe(WebsiteStatus::Closed)
            ->and($website->statusHistory()->count())->toBe(0);
    });
});

describe('a term renewed outside Banij', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->account = websiteTestAccount();
        $this->website = Website::factory()->forAccount($this->account)->active()->create();

        $this->record = fn (WebsiteDomain|WebsiteHosting $service, string $expires) => $this->actingAs($this->staff)
            ->put(route($service instanceof WebsiteDomain ? 'admin.websites.domains.update' : 'admin.websites.hostings.update', [$this->website->public_id, $service->id]), [
                ...($service instanceof WebsiteDomain
                    ? ['domain' => $service->domain, 'registrar' => 'BTCL', 'make_primary' => 0]
                    : ['plan' => $service->plan, 'provider' => 'Host']),
                'expires_at' => $expires,
                'auto_renew' => 0,
            ])
            ->assertSessionHasNoErrors();
    });

    it('opens a shop again once staff record the new date, and charges nothing', function (string $kind, WebsiteStatus $pending) {
        $service = $kind === 'domain'
            ? WebsiteDomain::factory()->expiringIn(-1)->create(['website_id' => $this->website->id])
            : WebsiteHosting::factory()->expiringIn(-1)->create(['website_id' => $this->website->id]);

        app(SweepWebsiteLifecycle::class)->handle();

        // Ended: still online, flagged until the new date is entered (2026-12-18).
        expect($this->website->refresh()->status)->toBe($pending)
            ->and($service->refresh()->status)->toBe(WebsiteServiceStatus::Expired);

        ($this->record)($service, now()->addYear()->toIso8601String());

        expect($this->website->refresh()->status)->toBe(WebsiteStatus::Active)
            ->and($service->refresh()->status)->toBe(WebsiteServiceStatus::Active)
            ->and($service->reminder_stage)->toBeNull()
            ->and(WebsiteCharge::query()->where('website_id', $this->website->id)->count())->toBe(0);

        // Falling due is cleared the same way, once the date is far enough ahead.
        $service->forceFill(['expires_at' => now()->addDays(10)])->save();
        app(SweepWebsiteLifecycle::class)->handle();
        expect($this->website->refresh()->status)->toBe($pending);

        ($this->record)($service, now()->addDays(20)->toIso8601String());
        expect($this->website->refresh()->status)->toBe($pending);

        ($this->record)($service, now()->addYear()->toIso8601String());
        expect($this->website->refresh()->status)->toBe(WebsiteStatus::Active);
    })->with([
        'domain' => ['domain', WebsiteStatus::DomainRenewalPending],
        'hosting' => ['hosting', WebsiteStatus::HostingRenewalPending],
    ]);

    it('keeps a shop closed for another reason, or whose other term has run out', function () {
        $domain = WebsiteDomain::factory()->expiringIn(-1)->create(['website_id' => $this->website->id]);
        $hosting = WebsiteHosting::factory()->expiringIn(-1)->create(['website_id' => $this->website->id]);

        app(SweepWebsiteLifecycle::class)->handle();
        expect($this->website->refresh()->status)->toBe(WebsiteStatus::DomainRenewalPending);

        // One of the two renewed: still waiting on the other.
        ($this->record)($domain, now()->addYear()->toIso8601String());
        expect($this->website->refresh()->status)->toBe(WebsiteStatus::DomainRenewalPending);

        ($this->record)($hosting, now()->addYear()->toIso8601String());
        expect($this->website->refresh()->status)->toBe(WebsiteStatus::Active);

        $this->website->forceFill(['status' => WebsiteStatus::Suspended])->save();
        ($this->record)($hosting, now()->addYears(2)->toIso8601String());
        expect($this->website->refresh()->status)->toBe(WebsiteStatus::Suspended);
    });

    it('tells the partner only how long is left, with no way to renew here', function () {
        WebsiteDomain::factory()->expiringIn(40)->create(['website_id' => $this->website->id]);

        $this->actingAs($this->account->owner)
            ->get(route('websites.section', ['website' => $this->website->public_id, 'section' => 'domain-and-hosting']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('time_left.domain.days_remaining', fn (int $days) => in_array($days, [39, 40], true))
                ->where('time_left.hosting', null));

        expect(Route::has('websites.domains.renew'))->toBeFalse()
            ->and(Route::has('websites.hostings.renew'))->toBeFalse();
    });
});

describe('the platform moving a website by hand', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
    });

    it('records the move, the reason and the note, and tells the partner', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->active()->create();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->post(route('admin.websites.status.store', $website->public_id), [
                'status' => WebsiteStatus::Suspended->value,
                'reason' => 'Selling goods the platform does not permit.',
                'internal_note' => 'Escalated by the catalogue team.',
                'public_note' => 'Your shop has been suspended. Contact support.',
            ])
            ->assertRedirect(route('admin.websites.show', $website->public_id));

        $website->refresh();
        $change = $website->statusHistory()->latest('id')->firstOrFail();

        expect($website->status)->toBe(WebsiteStatus::Suspended)
            ->and($website->suspended_at)->not->toBeNull()
            ->and($change->reason)->toBe('Selling goods the platform does not permit.')
            ->and($change->internal_note)->toBe('Escalated by the catalogue team.')
            ->and($change->public_note)->toBe('Your shop has been suspended. Contact support.');

        Notification::assertSentTo($account->owner, WebsiteStatusChanged::class);
    });

    it('asks for a reason, and refuses a move the map does not allow', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->create([
            'status' => WebsiteStatus::SetupPending,
        ]);

        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($staff)
            ->from(route('admin.websites.show', $website->public_id))
            ->post(route('admin.websites.status.store', $website->public_id), [
                'status' => WebsiteStatus::Suspended->value,
                'reason' => 'no',
            ])
            ->assertSessionHasErrors('reason');

        $this->actingAs($staff)
            ->from(route('admin.websites.show', $website->public_id))
            ->post(route('admin.websites.status.store', $website->public_id), [
                'status' => WebsiteStatus::Active->value,
                'reason' => 'Trying to skip the build entirely.',
            ])
            ->assertSessionHasErrors('status');

        expect($website->refresh()->status)->toBe(WebsiteStatus::SetupPending);
    });

    it('records a domain registration made by hand, and gives the website its address', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->inDevelopment()->create();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->post(route('admin.websites.domains.store', $website->public_id), [
                'domain' => 'nasrin-fashion.com.bd',
                'registrar' => 'BTCL',
                'term_months' => 12,
                'make_primary' => true,
            ])
            ->assertRedirect();

        $registration = WebsiteDomain::query()->firstOrFail();

        expect($registration->domain)->toBe('nasrin-fashion.com.bd')
            ->and($registration->status)->toBe(WebsiteServiceStatus::Active)
            ->and($website->refresh()->domain)->toBe('nasrin-fashion.com.bd')
            ->and($website->host())->toBe('nasrin-fashion.com.bd');
    });
});

describe('the history itself', function () {
    it('cannot be rewritten or removed', function () {
        $account = websiteTestAccount();
        $website = Website::factory()->forAccount($account)->active()->create();

        $website->recordStatusChange(
            null,
            WebsiteStatus::Active,
            new StatusChange(reason: 'opening'),
            ['source' => 'system'],
        );

        $change = $website->statusHistory()->firstOrFail();

        expect(fn () => $change->update(['reason' => 'something else']))
            ->toThrow(LogicException::class);

        expect(fn () => $change->delete())->toThrow(LogicException::class);
    });
});
