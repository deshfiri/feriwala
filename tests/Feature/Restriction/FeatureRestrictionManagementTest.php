<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Restriction\Actions\ExpireFeatureRestrictions;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\RestrictionNotice;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Restriction\FeatureRestrictionsChanged;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Staff restricting single features of a partner or vendor without suspending
 * it (D137): several at once, each for its own length, under one reason;
 * a new end for one; ending several; the history; the notices; and running out.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->admin = testPlatformStaff(PlatformRole::Admin);
    $this->account = testAccountWithPackageFeatures([
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::DedicatedWebsite->value => '1',
        PackageFeature::StaffLimit->value => '3',
    ]);
});

/** Staff whose password was confirmed a moment ago. */
function restrictionStaff(object $test, ?object $staff = null): object
{
    return $test->actingAs($staff ?? $test->admin)->withSession(['auth.password_confirmed_at' => time()]);
}

/** @return array<string, mixed> */
function restrictionPayload(array $items, string $reason = 'Under review'): array
{
    return ['restrictions' => $items, 'reason' => $reason];
}

it('applies several restrictions at once, each with its own end', function () {
    $this->travelTo(now()->startOfMinute());

    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
            ['feature' => 'wholesale_ordering', 'length' => '24_hours'],
            ['feature' => 'content_library', 'length' => 'until_removed'],
            ['feature' => 'coupon_management', 'length' => 'custom', 'ends_at' => now()->addDays(10)->format('Y-m-d\TH:i')],
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $rows = FeatureRestriction::query()->of($this->account)->get()->keyBy(fn ($row) => $row->feature->value);

    expect($rows)->toHaveCount(3)
        ->and($rows['wholesale_ordering']->ends_at->equalTo(now()->addHours(24)))->toBeTrue()
        ->and($rows['content_library']->ends_at)->toBeNull()
        ->and($rows['coupon_management']->ends_at->format('Y-m-d H:i'))->toBe(now()->addDays(10)->format('Y-m-d H:i'))
        ->and($rows['wholesale_ordering']->reason)->toBe('Under review')
        ->and($rows['wholesale_ordering']->applied_by)->toBe($this->admin->id);

    expect(AuditLog::query()->where('action', 'restriction.applied')->count())->toBe(3);

    // One notice for the whole change, to the owner, without the reason.
    Notification::assertSentToTimes($this->account->owner, FeatureRestrictionsChanged::class, 1);
    Notification::assertSentTo($this->account->owner, function (FeatureRestrictionsChanged $notice) {
        $data = $notice->toArray($this->account->owner);

        return $data['event'] === 'restriction.applied'
            && count($data['restrictions']) === 3
            && ! str_contains(json_encode($data), 'Under review');
    });

    expect(app(FeatureRestrictions::class)->restricts($this->account->refresh(), RestrictedFeature::WholesaleOrdering))->toBeTrue();
});

it('demands a reason, an end in the future, and a feature not already restricted', function () {
    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'wholesale_ordering', 'length' => '7_days']], ''))
        ->assertSessionHasErrors('reason');

    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
            ['feature' => 'wholesale_ordering', 'length' => 'custom', 'ends_at' => now()->subHour()->format('Y-m-d\TH:i')],
        ]))
        ->assertSessionHasErrors('restrictions.0.ends_at');

    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'wholesale_ordering', 'length' => '7_days']]))
        ->assertSessionHasNoErrors();

    // A second time, or sent twice: refused, nothing more written.
    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'wholesale_ordering', 'length' => '3_days']]))
        ->assertSessionHasErrors('restrictions');

    expect(FeatureRestriction::query()->of($this->account)->count())->toBe(1);
});

it('offers only what the account can use', function () {
    $bare = BusinessAccount::factory()->create();

    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $bare), restrictionPayload([['feature' => 'storefront_access', 'length' => '7_days']]))
        ->assertSessionHasErrors('restrictions');

    // A vendor's feature never applies to a partner.
    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'price_modification', 'length' => '7_days']]))
        ->assertSessionHasErrors('restrictions');

    restrictionStaff($this)
        ->get(route('admin.accounts.show', $bare))
        ->assertInertia(fn (Assert $page) => $page
            ->where('restrictions.offered', fn ($offered) => collect($offered)->pluck('value')->sort()->values()->all() === ['order_modification', 'wallet_withdrawal'])
            ->where('can.restrict', true));

    expect(FeatureRestriction::query()->count())->toBe(0);
});

it('asks for the password before restricting withdrawals or the storefront', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'wallet_withdrawal', 'length' => '7_days']]))
        ->assertRedirect(route('password.confirm'));

    expect(FeatureRestriction::query()->count())->toBe(0);

    // A feature that touches neither needs no password.
    $this->actingAs($this->admin)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'content_library', 'length' => '7_days']]))
        ->assertSessionHasNoErrors();

    expect(FeatureRestriction::query()->count())->toBe(1);
});

it('is refused to staff without the permission and to the account itself', function () {
    restrictionStaff($this, testPlatformStaff(PlatformRole::ContentManager))
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'content_library', 'length' => '7_days']]))
        ->assertForbidden();

    restrictionStaff($this, $this->account->owner)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'content_library', 'length' => '7_days']]))
        ->assertForbidden();

    expect(FeatureRestriction::query()->count())->toBe(0);
});

it('extends one restriction from now, leaves the others, and tells the account', function () {
    $this->travelTo(now()->startOfMinute());

    restrictionStaff($this)->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
        ['feature' => 'wholesale_ordering', 'length' => '24_hours'],
        ['feature' => 'content_library', 'length' => '3_days'],
    ]));
    $wholesale = FeatureRestriction::query()->where('feature', 'wholesale_ordering')->firstOrFail();
    $library = FeatureRestriction::query()->where('feature', 'content_library')->firstOrFail();
    Notification::fake();

    restrictionStaff($this)
        ->put(route('admin.accounts.restrictions.update', [$this->account, $wholesale]), ['length' => '30_days', 'reason' => 'Still open'])
        ->assertSessionHasNoErrors();

    expect($wholesale->refresh()->ends_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($wholesale->changed_by)->toBe($this->admin->id)
        ->and($library->refresh()->ends_at->equalTo(now()->addDays(3)))->toBeTrue();

    $entry = AuditLog::query()->where('action', 'restriction.extended')->sole();
    expect($entry->reason)->toBe('Still open')
        ->and($entry->before['ends_at'])->toBe(now()->addHours(24)->toIso8601String())
        ->and($entry->after['ends_at'])->toBe(now()->addDays(30)->toIso8601String());

    Notification::assertSentTo($this->account->owner, fn (FeatureRestrictionsChanged $notice) => $notice->event === 'restriction.extended');

    // Another account's restriction cannot be reached through this one.
    $other = testAccountWithPackageFeatures([PackageFeature::WholesaleEnabled->value => '1']);
    restrictionStaff($this)
        ->put(route('admin.accounts.restrictions.update', [$other, $wholesale]), ['length' => '7_days', 'reason' => 'x'])
        ->assertNotFound();
});

it('removes several restrictions at once and leaves the rest in force', function () {
    restrictionStaff($this)->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
        ['feature' => 'wholesale_ordering', 'length' => '7_days'],
        ['feature' => 'content_library', 'length' => '7_days'],
        ['feature' => 'coupon_management', 'length' => 'until_removed'],
    ]));
    $ids = FeatureRestriction::query()->whereIn('feature', ['wholesale_ordering', 'content_library'])->pluck('public_id')->all();
    Notification::fake();

    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.remove', $this->account), ['restrictions' => $ids, 'reason' => 'Resolved'])
        ->assertSessionHasNoErrors();

    $restrictions = app(FeatureRestrictions::class);
    $restrictions->forget();
    $account = $this->account->refresh();

    expect($restrictions->restricts($account, RestrictedFeature::WholesaleOrdering))->toBeFalse()
        ->and($restrictions->restricts($account, RestrictedFeature::ContentLibrary))->toBeFalse()
        ->and($restrictions->restricts($account, RestrictedFeature::CouponManagement))->toBeTrue();

    // Closed, never deleted: the rows are the history.
    expect(FeatureRestriction::query()->count())->toBe(3)
        ->and(FeatureRestriction::query()->where('end_kind', 'removed')->where('end_reason', 'Resolved')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'restriction.removed')->count())->toBe(2);

    Notification::assertSentToTimes($this->account->owner, FeatureRestrictionsChanged::class, 1);

    // Sent again: nothing left to end.
    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.remove', $this->account), ['restrictions' => $ids, 'reason' => 'Resolved'])
        ->assertSessionHasErrors('restrictions');
});

it('ends on time from the clock alone, and the sweep records and announces it once', function () {
    restrictionStaff($this)->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
        ['feature' => 'wholesale_ordering', 'length' => '24_hours'],
        ['feature' => 'content_library', 'length' => 'until_removed'],
    ]));
    Notification::fake();

    $this->travel(25)->hours();
    $restrictions = app(FeatureRestrictions::class);
    $restrictions->forget();

    // No sweep has run, and the feature is back already.
    expect($restrictions->restricts($this->account, RestrictedFeature::WholesaleOrdering))->toBeFalse()
        ->and($restrictions->restricts($this->account, RestrictedFeature::ContentLibrary))->toBeTrue();

    expect(app(ExpireFeatureRestrictions::class)->sweep())->toBe(1)
        ->and(app(ExpireFeatureRestrictions::class)->sweep())->toBe(0);

    $row = FeatureRestriction::query()->where('feature', 'wholesale_ordering')->sole();
    expect($row->end_kind)->toBe('expired')
        ->and($row->ended_at->equalTo($row->ends_at))->toBeTrue();

    $entry = AuditLog::query()->where('action', 'restriction.expired')->sole();
    expect($entry->actor_type)->toBe('system');

    Notification::assertSentToTimes($this->account->owner, FeatureRestrictionsChanged::class, 1);

    // It can be restricted again at once.
    restrictionStaff($this)
        ->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([['feature' => 'wholesale_ordering', 'length' => '7_days']]))
        ->assertSessionHasNoErrors();
});

it('shows staff what is in force, its history and a count in the list', function () {
    restrictionStaff($this)->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
        ['feature' => 'wholesale_ordering', 'length' => '7_days'],
        ['feature' => 'content_library', 'length' => 'until_removed'],
    ], 'Chargebacks'));

    restrictionStaff($this)
        ->get(route('admin.accounts.show', $this->account))
        ->assertInertia(fn (Assert $page) => $page
            ->has('restrictions.in_force', 2)
            ->where('restrictions.in_force.0.reason', 'Chargebacks')
            ->has('restrictions.history', 2)
            ->where('restrictions.history.0.event', 'restriction.applied')
            ->where('restrictions.may_restrict', true));

    restrictionStaff($this)
        ->get(route('admin.accounts.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.data', fn ($rows) => collect($rows)->firstWhere('id', $this->account->public_id)['restrictions_in_force'] === 2));
});

it('restricts a vendor from its own page, for the supplier manager', function () {
    $supplier = Supplier::factory()->create();
    $manager = testPlatformStaff(PlatformRole::SupplierManager);

    restrictionStaff($this, $manager)
        ->post(route('admin.suppliers.restrictions.store', $supplier), restrictionPayload([
            ['feature' => 'price_modification', 'length' => '3_days'],
            ['feature' => 'withdrawal_requests', 'length' => 'until_removed'],
        ]))
        ->assertSessionHasNoErrors();

    expect(FeatureRestriction::query()->where('supplier_id', $supplier->id)->count())->toBe(2);
    Notification::assertSentTo($supplier, FeatureRestrictionsChanged::class);

    // A partner's feature never applies to a vendor.
    restrictionStaff($this, $manager)
        ->post(route('admin.suppliers.restrictions.store', $supplier), restrictionPayload([['feature' => 'wholesale_ordering', 'length' => '3_days']]))
        ->assertSessionHasErrors('restrictions');

    restrictionStaff($this, $manager)
        ->get(route('admin.suppliers.show', $supplier))
        ->assertInertia(fn (Assert $page) => $page
            ->has('restrictions.in_force', 2)
            ->where('supplier.can_restrict', true));
});

it('words the notice in the reader language when it is read', function () {
    restrictionStaff($this)->post(route('admin.accounts.restrictions.store', $this->account), restrictionPayload([
        ['feature' => 'content_library', 'length' => 'until_removed'],
    ]));

    $notice = new FeatureRestrictionsChanged('restriction.applied', [[
        'id' => 'x', 'feature' => 'content_library', 'ends_at' => null,
    ]]);
    $data = $notice->toArray($this->account->owner);

    app()->setLocale('en');
    expect(RestrictionNotice::description($data))->toContain('Content Library')->toContain('until removed');

    app()->setLocale('bn');
    expect(RestrictionNotice::description($data))->toContain('কনটেন্ট লাইব্রেরি');
});
