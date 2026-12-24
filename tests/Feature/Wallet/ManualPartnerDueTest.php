<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerPayableEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\WalletService;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/*
 * D122: a due Banij adds for a Partner by hand. It is one more kind of what a
 * Partner owes, so it is taken from the wallet the same way: at once as far as
 * the wallet can spend, the rest from money that arrives later, never below
 * zero, and no more once it is paid. Adjusting and cancelling it, as any
 * payable, is tested in PayableAdjustmentTest (D125).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->wallet = app(OpenWallet::class)->handle($this->account);
    $this->manager = testPlatformStaff(PlatformRole::WalletManager);
});

/** Staff whose password was confirmed a moment ago, as the money routes ask. */
function manualDueStaff(User $actor): TestCase
{
    return test()->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()]);
}

/** Money arriving in the wallet, which sets off the recovery of what is owed. */
function manualDueCredit(string $amount): void
{
    app(WalletService::class)->credit(
        test()->wallet->refresh(),
        LedgerTransactionType::TopUpCredit,
        Money::fromDecimal($amount, Currency::BDT),
        new PostingContext(source: 'test', description: 'Money arrives', idempotencyKey: 'manual-due-credit-'.Str::random(8)),
    );
}

/** @param  array<string, mixed>  $over */
function manualDueAdd(array $over = []): TestResponse
{
    return manualDueStaff(test()->manager)->post(route('admin.partner-payables.store'), [
        'account' => test()->account->public_id,
        'amount' => '1000.00',
        'reason' => 'Courier charge for March, not paid yet.',
        'staff_reference' => 'INV-204',
        'idempotency_key' => (string) Str::uuid(),
        ...$over,
    ]);
}

function manualDue(): PartnerPayable
{
    return PartnerPayable::query()->where('kind', PartnerPayable::MANUAL_DUE)->sole();
}

it('adds a due, takes what the wallet can spend at once, and carries the rest', function () {
    manualDueCredit('300.00');

    manualDueAdd()->assertRedirect()->assertSessionHasNoErrors();

    $due = manualDue();
    $taken = LedgerEntry::query()->where('type', LedgerTransactionType::ManualDueDebit->value)->sole();

    expect($due->business_account_id)->toBe($this->account->id)
        ->and($due->order_id)->toBeNull()
        ->and($due->reason)->toBe('Courier charge for March, not paid yet.')
        ->and($due->staff_reference)->toBe('INV-204')
        ->and($due->raised_by_id)->toBe($this->manager->id)
        ->and($due->original_amount->toDecimal())->toBe('1000.00')
        ->and($due->recovered_amount->toDecimal())->toBe('300.00')
        ->and($due->remaining()->toDecimal())->toBe('700.00')
        ->and($due->status)->toBe(PartnerPayableStatus::PartiallyPaid)
        ->and($taken->debit->toDecimal())->toBe('300.00')
        ->and($this->wallet->refresh()->total->toDecimal())->toBe('0.00')
        ->and(AuditLog::query()->where('action', 'partner_payable.manual_raised')->where('actor_id', $this->manager->id)->exists())->toBeTrue();
});

it('takes the rest from later money until it is paid, then takes no more', function () {
    manualDueAdd()->assertSessionHasNoErrors();
    expect(manualDue()->remaining()->toDecimal())->toBe('1000.00');

    manualDueCredit('400.00');
    expect(manualDue()->remaining()->toDecimal())->toBe('600.00')
        ->and($this->wallet->refresh()->total->toDecimal())->toBe('0.00');

    manualDueCredit('1000.00');
    $due = manualDue();
    expect($due->remaining()->toDecimal())->toBe('0.00')
        ->and($due->status)->toBe(PartnerPayableStatus::Paid)
        ->and($due->settled_at)->not->toBeNull()
        ->and($this->wallet->refresh()->total->toDecimal())->toBe('400.00');

    manualDueCredit('100.00');
    expect($this->wallet->refresh()->total->toDecimal())->toBe('500.00')
        ->and($due->entries()->where('type', PartnerPayableEntry::RECOVERED)->count())->toBe(2)
        ->and(LedgerEntry::query()->where('type', LedgerTransactionType::ManualDueDebit->value)->sum('debit'))->toEqual('1000.00');
});

it('adds one due when the same form is sent twice', function () {
    $key = (string) Str::uuid();

    manualDueAdd(['idempotency_key' => $key])->assertSessionHasNoErrors();
    manualDueAdd(['idempotency_key' => $key])->assertSessionHasNoErrors();

    expect(PartnerPayable::query()->where('kind', PartnerPayable::MANUAL_DUE)->count())->toBe(1);
});

it('refuses a due with no partner, no amount or no reason', function (array $over, string $field) {
    manualDueAdd($over)->assertSessionHasErrors($field);

    expect(PartnerPayable::query()->count())->toBe(0);
})->with([
    'no partner' => [['account' => 'not-a-partner'], 'account'],
    'nothing owed' => [['amount' => '0.00'], 'amount'],
    'no reason' => [['reason' => ''], 'reason'],
]);

it('takes the right to adjust wallets, and a confirmed password', function () {
    $reader = testPlatformStaff(PlatformRole::FinanceManager);

    $this->actingAs($reader)->get(route('admin.partner-payables.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can_add', false));
    manualDueStaff($reader)->post(route('admin.partner-payables.store'), [
        'account' => $this->account->public_id, 'amount' => '10.00', 'reason' => 'Courier charge for March.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertForbidden();

    // Somebody whose password was not confirmed is asked for it first.
    $this->flushSession();
    $this->actingAs($this->manager)->post(route('admin.partner-payables.store'), [
        'account' => $this->account->public_id, 'amount' => '10.00', 'reason' => 'Courier charge for March.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect(route('password.confirm'));

    // A Partner never reaches it, password or not.
    manualDueStaff($this->account->owner)->post(route('admin.partner-payables.store'), [
        'account' => $this->account->public_id, 'amount' => '10.00', 'reason' => 'Courier charge for March.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertForbidden();

    expect(PartnerPayable::query()->count())->toBe(0);

    // The list of Partners is sent only when the form asks for it.
    $this->actingAs($this->manager)->get(route('admin.partner-payables.index'))
        ->assertInertia(fn (Assert $page) => $page->where('can_add', true)->missing('partners'));
    $this->actingAs($this->manager)->get(route('admin.partner-payables.index'), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'admin/partner-payables/index',
        'X-Inertia-Partial-Data' => 'partners',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ])->assertJsonPath('props.partners.0.id', $this->account->public_id);
});

it('shows the Partner their due with its reason, and Banij as who added it', function () {
    manualDueCredit('300.00');
    manualDueAdd();
    $due = manualDue();
    manualDueStaff($this->manager)->post(route('admin.partner-payables.adjust', $due->public_id), ['amount' => '800.00', 'reason' => 'Banij agreed to take less.', 'idempotency_key' => (string) Str::uuid()])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->account->owner)->get(route('wallet.payables.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('payables.data.0.kind', 'manual')
            ->where('payables.data.0.order', null)
            ->where('payables.data.0.reason', 'Courier charge for March, not paid yet.')
            ->where('totals.original.amount', '1000.00')
            ->where('totals.recovered.amount', '300.00')
            ->where('totals.outstanding.amount', '500.00'));

    $this->actingAs($this->account->owner)->get(route('wallet.payables.show', $due->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('payable.raised_by', __('payables.manual.by_banij'))
            ->where('payable.staff_reference', 'INV-204')
            ->where('payable.entries.1.type_label', __('payables.entries.reversed_by_staff'))
            ->where('payable.entries.1.by', null)
            ->has('settle'));

    // Another Partner never sees it.
    $other = testBusinessAccount(AccountStatus::Active);
    $this->actingAs($other->owner)->get(route('wallet.payables.show', $due->public_id))->assertNotFound();
});

it('tells the Partner in words of its own', function () {
    manualDueAdd();

    $events = DB::table('notifications')->where('notifiable_id', $this->account->owner->id)->pluck('data')
        ->map(fn (string $data) => json_decode($data, true)['event']);

    expect($events->all())->toBe(['wallet.due_raised']);
});

it('keeps what a due was added for as it was written', function () {
    manualDueAdd();

    expect(fn () => DB::table('partner_payables')->where('kind', PartnerPayable::MANUAL_DUE)->update(['reason' => 'Something else entirely.']))
        ->toThrow(QueryException::class);
});
