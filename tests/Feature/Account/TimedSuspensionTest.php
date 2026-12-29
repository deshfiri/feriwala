<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\ChangeSuspensionEnd;
use App\Domain\Account\Actions\CloseAccount;
use App\Domain\Account\Actions\EndSuspensionsThatRanOut;
use App\Domain\Account\Actions\ReactivateAccount;
use App\Domain\Account\Actions\ReopenAccount;
use App\Domain\Account\Actions\SuspendAccount;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Supplier\Actions\SuspendSupplier;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Notifications\Account\AccountReactivated;
use App\Notifications\Account\AccountSuspended;
use App\Notifications\Account\AccountSuspensionChanged;
use App\Notifications\Supplier\SupplierReactivated;
use App\Notifications\Supplier\SupplierSuspended;
use App\Notifications\Supplier\SupplierSuspensionChanged;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A suspension for a period, which ends by itself (D149), for a partner and a
 * vendor alike.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 15:00', config('app.timezone')));

    // Suspending a vendor is the Vendor Manager's, not the Admin's.
    $this->admin = testPlatformStaff(PlatformRole::Admin)->givePermissionTo('supplier.suspend');
});

/** @return array<string, array{0: Closure(): (BusinessAccount|Supplier), 1: string, 2: string, 3: string, 4: string}> */
dataset('suspendable', [
    'a partner' => [fn () => testBusinessAccount(AccountStatus::Active), 'admin.accounts.suspend', 'admin.accounts.suspension.update', 'admin.accounts.show', 'can.change_suspension'],
    'a vendor' => [fn () => Supplier::factory()->create(['status' => SupplierStatus::Approved]), 'admin.suppliers.suspension.store', 'admin.suppliers.suspension.update', 'admin.suppliers.show', 'supplier.can_change_suspension'],
]);

function timedSuspensionNotified(BusinessAccount|Supplier $holder): User|Supplier
{
    return $holder instanceof Supplier ? $holder : $holder->owner;
}

it('suspends for the period staff choose, and opens again by itself when it is over', function (Closure $make, string $suspend, string $update, string $show) {
    $holder = $make();

    $this->actingAs($this->admin)
        ->post(route($suspend, $holder), ['reason' => 'Investigating.', 'length' => '3_days'])
        ->assertSessionHasNoErrors();

    $end = now()->addDays(3);
    expect($holder->refresh()->isSuspended())->toBeTrue()
        ->and($holder->suspended_until?->equalTo($end))->toBeTrue();
    $this->get(route($show, $holder))->assertInertia(fn (Assert $page) => $page
        ->where('suspension.suspended', true)
        ->where('suspension.until', $end->toIso8601String())
        ->has('suspension.lengths', 7));

    $this->travelTo($end->subSecond());
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0)
        ->and($holder->refresh()->isSuspended())->toBeTrue();

    $this->travelTo($end);
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(1)
        ->and($holder->refresh()->isSuspended())->toBeFalse()
        ->and($holder->status)->toBeIn([AccountStatus::Active, SupplierStatus::Approved])
        ->and($holder->suspended_until)->toBeNull();

    $entry = AuditLog::query()->whereIn('action', ['account.reactivated', 'supplier.reactivated'])->sole();
    expect($entry->actor_id)->toBeNull()->and($entry->actor_type)->toBe('system')
        ->and($holder->statusHistory()->reorder('id', 'desc')->first()->changed_by)->toBeNull();
    Notification::assertSentTo(timedSuspensionNotified($holder), $holder instanceof Supplier ? SupplierReactivated::class : AccountReactivated::class);

    // Once, however often it looks.
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0);
})->with('suspendable');

it('lasts until staff lift it when no period is chosen', function (Closure $make, string $suspend, string $update, string $show, string $can) {
    foreach ([[], ['length' => 'until_removed']] as $period) {
        $holder = $make();
        $this->actingAs($this->admin)->post(route($suspend, $holder), ['reason' => 'Investigating.', ...$period])->assertSessionHasNoErrors();

        expect($holder->refresh()->isSuspended())->toBeTrue()->and($holder->suspended_until)->toBeNull();
    }

    $this->travel(5)->years();
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0)->and($holder->refresh()->isSuspended())->toBeTrue();
})->with('suspendable');

it('takes a date and time of its own, in Banij\'s time zone, but never one gone by', function (Closure $make, string $suspend) {
    $holder = $make();
    $this->actingAs($this->admin);

    foreach ([['ends_at' => '2027-01-05T14:59'], ['ends_at' => ''], ['ends_at' => 'soon']] as $wrong) {
        $this->post(route($suspend, $holder), ['reason' => 'Investigating.', 'length' => 'custom', ...$wrong])->assertSessionHasErrors('ends_at');
    }
    $this->post(route($suspend, $holder), ['reason' => 'Investigating.', 'length' => 'for_ever'])->assertSessionHasErrors('length');
    expect($holder->refresh()->isSuspended())->toBeFalse();

    $this->post(route($suspend, $holder), ['reason' => 'Investigating.', 'length' => 'custom', 'ends_at' => '2027-01-09T18:30'])->assertSessionHasNoErrors();
    expect($holder->refresh()->suspended_until?->timezone(config('app.timezone'))->format('Y-m-d H:i'))->toBe('2027-01-09 18:30');
})->with('suspendable');

it('is given another end, later, sooner or none, with a reason, and the holder is told', function (Closure $make, string $suspend, string $update, string $show, string $can) {
    $holder = $make();
    $this->actingAs($this->admin)->put(route($update, $holder), ['reason' => 'Too soon.', 'length' => '3_days'])->assertSessionHasErrors('reason');
    $this->post(route($suspend, $holder), ['reason' => 'Investigating.', 'length' => '3_days'])->assertSessionHasNoErrors();
    $this->get(route($show, $holder))->assertInertia(fn (Assert $page) => $page->where($can, true));

    $this->put(route($update, $holder), ['length' => '30_days'])->assertSessionHasErrors('reason');
    $history = $holder->statusHistory()->count();
    $this->put(route($update, $holder), ['reason' => 'Needs longer.', 'length' => '30_days'])->assertSessionHasNoErrors();
    expect($holder->refresh()->suspended_until?->equalTo(now()->addDays(30)))->toBeTrue();

    $this->travel(3)->days();
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0);

    $this->put(route($update, $holder), ['reason' => 'Open-ended now.', 'length' => 'until_removed'])->assertSessionHasNoErrors();
    expect($holder->refresh()->suspended_until)->toBeNull()
        ->and($holder->isSuspended())->toBeTrue()
        ->and($holder->statusHistory()->count())->toBe($history);

    $entries = AuditLog::query()->whereIn('action', ['account.suspension_changed', 'supplier.suspension_changed'])->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->reason)->toBe('Needs longer.')
        ->and($entries[1]->after['suspended_until'])->toBeNull();
    Notification::assertSentToTimes(timedSuspensionNotified($holder), $holder instanceof Supplier ? SupplierSuspensionChanged::class : AccountSuspensionChanged::class, 2);
})->with('suspendable');

it('is changed only by those who may suspend', function (Closure $make, string $suspend, string $update, string $show) {
    $holder = $make();
    $viewer = User::factory()->staff()->create();
    $viewer->givePermissionTo(['account.view', 'supplier.view', 'account.reactivate']);

    $this->actingAs($viewer)->put(route($update, $holder), ['reason' => 'No.', 'length' => '3_days'])->assertForbidden();
    if ($holder instanceof BusinessAccount) {
        $this->actingAs($holder->owner)->put(route($update, $holder), ['reason' => 'Mine.', 'length' => '24_hours'])->assertForbidden();
    }
})->with('suspendable');

it('does not hand its end on to a later suspension', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    app(SuspendAccount::class)->handle($account, $this->admin->id, 'First.', until: CarbonImmutable::now()->addDay());
    app(ReactivateAccount::class)->handle($account, $this->admin->id, 'Cleared.');
    expect($account->refresh()->suspended_until)->toBeNull();

    app(SuspendAccount::class)->handle($account, null, 'Second.');
    $this->travel(2)->days();

    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0)
        // Nothing but its time being over lifts one with nobody deciding it.
        ->and(fn () => app(ReactivateAccount::class)->handle($account, null, 'Now.'))->toThrow(InvalidArgumentException::class)
        ->and($account->refresh()->status)->toBe(AccountStatus::Suspended);
});

it('stays closed when its account is closed meanwhile, and goes on where it was when reopened', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $end = CarbonImmutable::now()->addDays(7);
    app(SuspendAccount::class)->handle($account, $this->admin->id, 'Investigating.', until: $end);
    app(CloseAccount::class)->handle($account, $this->admin->id, 'Requested.');

    $this->travel(8)->days();
    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(0)
        ->and($account->refresh()->status)->toBe(AccountStatus::Closed);

    app(ReopenAccount::class)->handle($account, $this->admin->id, 'Back.');
    expect($account->refresh()->status)->toBe(AccountStatus::Suspended)
        ->and($account->suspended_until?->equalTo($end))->toBeTrue()
        ->and(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(1)
        ->and($account->refresh()->status)->toBe(AccountStatus::Active);
});

it('lifts the others when one cannot be lifted', function () {
    $ends = CarbonImmutable::now()->addDay();
    [$first, $second] = [testBusinessAccount(AccountStatus::Active), testBusinessAccount(AccountStatus::Active)];
    foreach ([$first, $second] as $account) {
        app(SuspendAccount::class)->handle($account, $this->admin->id, 'Investigating.', until: $ends);
    }
    $this->travel(2)->days();
    BusinessAccount::saving(function (BusinessAccount $account) use ($first): void {
        throw_if($account->is($first), RuntimeException::class, 'Broken.');
    });

    expect(app(EndSuspensionsThatRanOut::class)->sweep())->toBe(1)
        ->and($first->refresh()->isSuspended())->toBeTrue()
        ->and($second->refresh()->isSuspended())->toBeFalse();
});

it('tells the holder when it ends, on the screen, by email and in the bell, never why', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $owner = $account->owner;
    $until = CarbonImmutable::parse('2027-01-08 15:00', config('app.timezone'));
    app(SuspendAccount::class)->handle($account, $this->admin->id, 'Fraud ring.', 'We are checking your payments.', until: $until);

    $this->actingAs($owner)->get(route('account.restricted'))->assertInertia(fn (Assert $page) => $page
        ->where('restriction', 'suspended')->where('suspended_until', $until->toIso8601String()));

    Notification::assertSentTo($owner, AccountSuspended::class, function (AccountSuspended $notice) use ($owner) {
        $mail = implode(' ', $notice->toMail($owner)->introLines);
        $owner->notifications()->create(['id' => (string) Str::uuid(), 'type' => $notice::class, 'data' => $notice->toArray($owner)]);

        return str_contains($mail, 'It opens again by itself on 8 Jan 2027, 3:00 PM.') && ! str_contains($mail, 'Fraud ring');
    });
    expect(app(RecentNotifications::class)->forUser($owner)[0]->description)
        ->toBe('We are checking your payments. It opens again by itself on 8 Jan 2027, 3:00 PM.');

    // With no end there is none to speak of.
    app(ChangeSuspensionEnd::class)->handle($account, $this->admin->id, null, 'Open-ended.');
    $this->actingAs($owner->fresh())->get(route('account.restricted'))->assertInertia(fn (Assert $page) => $page->where('suspended_until', null));
    Notification::assertSentTo($owner, AccountSuspensionChanged::class, fn (AccountSuspensionChanged $notice) => str_contains(
        implode(' ', $notice->toMail($owner)->introLines), 'stays suspended until our team lifts it',
    ));
});

it('tells a vendor the same', function () {
    $supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $until = CarbonImmutable::parse('2027-01-08 15:00', config('app.timezone'));
    app(SuspendSupplier::class)->handle($supplier, $this->admin->id, 'Fraud ring.', until: $until);

    supplierTestSignIn($supplier->refresh());
    $this->get(route('supplier.restricted'))->assertInertia(fn (Assert $page) => $page->where('suspended_until', $until->toIso8601String()));
    Notification::assertSentTo($supplier, SupplierSuspended::class, fn (SupplierSuspended $notice) => str_contains(
        implode(' ', $notice->toMail($supplier)->introLines), 'It opens again by itself on 8 Jan 2027, 3:00 PM.',
    ));
});

it('is looked at every minute', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event) => $event->description === 'Lift suspensions whose period is over (D149)' || $event->getSummaryForDisplay() === 'suspension-expiry');

    expect($event->expression)->toBe('* * * * *');
});
