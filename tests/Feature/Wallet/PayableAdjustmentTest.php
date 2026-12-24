<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerPayableAdjustment;
use App\Domain\Order\Models\PartnerPayableEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\WalletService;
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
 * D125: staff adjust any payable, paid or not. Raising it adds the difference,
 * taken from the wallet as money allows. Lowering it lets go of what was never
 * taken first and gives back what was paid above the new amount. Nothing gives
 * everything back and stays open; Cancel gives everything back and is final.
 * The same click never gives back twice.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->wallet = app(OpenWallet::class)->handle($this->account);
    $this->manager = testPlatformStaff(PlatformRole::WalletManager);
});

function payableAdjustStaff(User $actor): TestCase
{
    return test()->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()]);
}

function payableAdjustCredit(string $amount): void
{
    app(WalletService::class)->credit(
        test()->wallet->refresh(),
        LedgerTransactionType::TopUpCredit,
        Money::fromDecimal($amount, Currency::BDT),
        new PostingContext(source: 'test', description: 'Money arrives', idempotencyKey: 'payable-adjust-credit-'.Str::random(8)),
    );
}

/** A due of `$amount`, of which the wallet pays `$paid` at once. */
function payableAdjustDue(string $amount, string $paid = '0.00'): PartnerPayable
{
    if ($paid !== '0.00') {
        payableAdjustCredit($paid);
    }

    return app(PartnerPayables::class)->raiseManual(test()->account, Money::fromDecimal($amount, Currency::BDT), 'Courier charge for March, not paid yet.', null, test()->manager, (string) Str::uuid());
}

function payableAdjust(PartnerPayable $payable, string $amount, ?string $key = null): TestResponse
{
    return payableAdjustStaff(test()->manager)->post(route('admin.partner-payables.adjust', $payable->public_id), [
        'amount' => $amount,
        'reason' => 'Banij agreed to take less.',
        'idempotency_key' => $key ?? (string) Str::uuid(),
    ]);
}

function payableAdjustWallet(): string
{
    return test()->wallet->refresh()->total->toDecimal();
}

it('raises a paid payable and takes the difference from the wallet as it can', function () {
    $due = payableAdjustDue('1000.00', '1000.00');
    expect($due->status)->toBe(PartnerPayableStatus::Paid);

    payableAdjustCredit('200.00');
    payableAdjust($due, '1500.00')->assertSessionHasNoErrors();

    $due->refresh();
    expect($due->increased_amount->toDecimal())->toBe('500.00')
        ->and($due->amount()->toDecimal())->toBe('1500.00')
        ->and($due->recovered_amount->toDecimal())->toBe('1200.00')
        ->and($due->remaining()->toDecimal())->toBe('300.00')
        ->and($due->status)->toBe(PartnerPayableStatus::PartiallyPaid)
        ->and($due->settled_at)->toBeNull()
        ->and(payableAdjustWallet())->toBe('0.00')
        ->and($due->entries()->where('type', PartnerPayableEntry::INCREASED)->sole()->method)->toBe(PartnerPayableEntry::BY_STAFF);

    // The rest arrives with the next money, as for any due.
    payableAdjustCredit('500.00');
    expect($due->refresh()->status)->toBe(PartnerPayableStatus::Paid)
        ->and(payableAdjustWallet())->toBe('200.00');
});

it('lowers below what was paid and gives the excess back to the wallet', function () {
    $due = payableAdjustDue('1000.00', '700.00');

    payableAdjust($due, '400.00')->assertSessionHasNoErrors();

    $due->refresh();
    $adjustment = $due->adjustments()->sole();
    $refund = LedgerEntry::query()->where('type', LedgerTransactionType::ReturnAdjustment->value)->sole();

    expect($adjustment->amount_before->toDecimal())->toBe('1000.00')
        ->and($adjustment->amount_after->toDecimal())->toBe('400.00')
        ->and($adjustment->let_go->toDecimal())->toBe('300.00')
        ->and($adjustment->refunded->toDecimal())->toBe('300.00')
        ->and($due->amount()->toDecimal())->toBe('400.00')
        ->and($due->recovered_amount->toDecimal())->toBe('400.00')
        ->and($due->remaining()->toDecimal())->toBe('0.00')
        ->and($due->status)->toBe(PartnerPayableStatus::Paid)
        ->and($refund->credit->toDecimal())->toBe('300.00')
        ->and(payableAdjustWallet())->toBe('300.00')
        ->and(AuditLog::query()->where('action', 'partner_payable.adjusted')->where('actor_id', $this->manager->id)->sole()->after['refunded'])->toBe('300.00');
});

it('lowers what is still owed first, giving nothing back while the new amount covers what was paid', function () {
    $due = payableAdjustDue('1000.00', '300.00');

    payableAdjust($due, '600.00')->assertSessionHasNoErrors();

    $due->refresh();
    expect($due->remaining()->toDecimal())->toBe('300.00')
        ->and($due->recovered_amount->toDecimal())->toBe('300.00')
        ->and($due->status)->toBe(PartnerPayableStatus::PartiallyPaid)
        ->and(LedgerEntry::query()->where('type', LedgerTransactionType::ReturnAdjustment->value)->count())->toBe(0)
        ->and(payableAdjustWallet())->toBe('0.00');
});

it('sets it to nothing, giving everything back, and it can still be raised again', function () {
    $due = payableAdjustDue('1000.00', '650.00');

    payableAdjust($due, '0.00')->assertSessionHasNoErrors();

    $due->refresh();
    expect($due->status)->toBe(PartnerPayableStatus::Reversed)
        ->and($due->recovered_amount->toDecimal())->toBe('0.00')
        ->and($due->remaining()->toDecimal())->toBe('0.00')
        ->and(payableAdjustWallet())->toBe('650.00');

    $this->actingAs($this->manager)->get(route('admin.partner-payables.show', $due->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can_adjust', true)
            ->where('payable.status_label', __('payables.adjust.zero_status')));

    payableAdjust($due, '200.00')->assertSessionHasNoErrors();
    expect($due->refresh()->status)->toBe(PartnerPayableStatus::Paid)
        ->and($due->amount()->toDecimal())->toBe('200.00')
        ->and(payableAdjustWallet())->toBe('450.00');
});

it('cancels for good, giving back everything paid', function () {
    $due = payableAdjustDue('1000.00', '400.00');

    payableAdjustStaff($this->manager)->post(route('admin.partner-payables.cancel', $due->public_id), [
        'reason' => 'Banij agreed to waive it.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();

    $due->refresh();
    expect($due->status)->toBe(PartnerPayableStatus::Cancelled)
        ->and($due->remaining()->toDecimal())->toBe('0.00')
        ->and($due->recovered_amount->toDecimal())->toBe('0.00')
        ->and(payableAdjustWallet())->toBe('400.00')
        ->and($due->adjustments()->sole()->kind)->toBe(PartnerPayableAdjustment::CANCEL)
        ->and(AuditLog::query()->where('action', 'partner_payable.cancelled')->exists())->toBeTrue();

    // Final: no more adjusting, and nothing more is taken from new money.
    payableAdjust($due, '500.00')->assertForbidden();
    payableAdjustCredit('100.00');
    expect($due->refresh()->recovered_amount->toDecimal())->toBe('0.00')
        ->and(payableAdjustWallet())->toBe('500.00');

    $this->actingAs($this->manager)->get(route('admin.partner-payables.show', $due->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('can_adjust', false)->where('payable.status', 'cancelled'));
});

it('gives back once when the same form is sent twice', function () {
    $due = payableAdjustDue('1000.00', '1000.00');
    $key = (string) Str::uuid();

    payableAdjust($due, '600.00', $key)->assertSessionHasNoErrors();
    payableAdjust($due, '600.00', $key)->assertSessionHasNoErrors();

    expect($due->refresh()->adjustments()->count())->toBe(1)
        ->and(LedgerEntry::query()->where('type', LedgerTransactionType::ReturnAdjustment->value)->sum('credit'))->toEqual('400.00')
        ->and(payableAdjustWallet())->toBe('400.00');
});

it('refuses no change, a negative amount and a missing reason', function () {
    $due = payableAdjustDue('1000.00');

    payableAdjust($due, '1000.00')->assertSessionHasErrors('amount');
    payableAdjust($due, '-5.00')->assertSessionHasErrors('amount');
    payableAdjustStaff($this->manager)->post(route('admin.partner-payables.adjust', $due->public_id), [
        'amount' => '500.00', 'reason' => '', 'idempotency_key' => (string) Str::uuid(),
    ])->assertSessionHasErrors('reason');

    expect($due->refresh()->adjustments()->count())->toBe(0);
});

it('shows the breakdown first and writes nothing', function () {
    $due = payableAdjustDue('1000.00', '700.00');

    $this->actingAs($this->manager)->postJson(route('admin.partner-payables.preview', $due->public_id), ['amount' => '400.00'])
        ->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('preview.amount_before.amount', '1000.00')
        ->assertJsonPath('preview.amount_after.amount', '400.00')
        ->assertJsonPath('preview.let_go.amount', '300.00')
        ->assertJsonPath('preview.refund.amount', '300.00')
        ->assertJsonPath('preview.outstanding_after.amount', '0.00')
        ->assertJsonPath('preview.status_after', 'paid');

    $this->actingAs($this->manager)->postJson(route('admin.partner-payables.preview', $due->public_id), ['cancel' => true])
        ->assertJsonPath('preview.refund.amount', '700.00')
        ->assertJsonPath('preview.status_after', 'cancelled');

    $this->actingAs($this->manager)->postJson(route('admin.partner-payables.preview', $due->public_id), ['amount' => '1000.00'])
        ->assertJsonPath('valid', false);

    expect($due->refresh()->adjustments()->count())->toBe(0)
        ->and(payableAdjustWallet())->toBe('0.00');
});

it('adjusts what a sale raised, and a later return lowers it only by what the sale lost', function () {
    $order = Order::factory()->create(['business_account_id' => $this->account->id]);
    $payable = app(PartnerPayables::class)->raise($order, Money::fromDecimal('100.00', Currency::BDT), ['lines' => []]);

    payableAdjust($payable, '150.00')->assertSessionHasNoErrors();
    expect($payable->refresh()->amount()->toDecimal())->toBe('150.00');

    // The sale now leaves 60 owing instead of 100: 40 less, from 150.
    DB::transaction(fn () => app(PartnerPayables::class)->follow($order, Money::fromDecimal('60.00', Currency::BDT), 'Products came back.'));
    expect($payable->refresh()->amount()->toDecimal())->toBe('110.00');

    // Undone entirely: 60 more, never below nothing.
    DB::transaction(fn () => app(PartnerPayables::class)->follow($order, Money::zero(Currency::BDT), 'Order was cancelled.'));
    expect($payable->refresh()->amount()->toDecimal())->toBe('50.00')
        ->and($payable->status)->toBe(PartnerPayableStatus::Pending);
});

it('counts a sale payable staff set to nothing as charged, not undone by its sale', function () {
    $order = Order::factory()->create(['business_account_id' => $this->account->id]);
    $payable = app(PartnerPayables::class)->raise($order, Money::fromDecimal('100.00', Currency::BDT), ['lines' => []]);

    payableAdjust($payable, '0.00')->assertSessionHasNoErrors();

    expect($payable->refresh()->status)->toBe(PartnerPayableStatus::Reversed)
        ->and($payable->wasUndoneBySale())->toBeFalse();
});

it('takes the right to adjust wallets and a confirmed password', function () {
    $due = payableAdjustDue('1000.00');
    $reader = testPlatformStaff(PlatformRole::FinanceManager);

    $this->actingAs($reader)->get(route('admin.partner-payables.show', $due->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('can_adjust', false));
    payableAdjustStaff($reader)->post(route('admin.partner-payables.adjust', $due->public_id), [
        'amount' => '10.00', 'reason' => 'Banij agreed to take less.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertForbidden();
    $this->actingAs($reader)->postJson(route('admin.partner-payables.preview', $due->public_id), ['amount' => '10.00'])->assertForbidden();

    $this->flushSession();
    $this->actingAs($this->manager)->post(route('admin.partner-payables.adjust', $due->public_id), [
        'amount' => '10.00', 'reason' => 'Banij agreed to take less.', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect(route('password.confirm'));

    expect($due->refresh()->adjustments()->count())->toBe(0);
});

it('tells the Partner, and shows them the refund without the staff name', function () {
    $due = payableAdjustDue('1000.00', '1000.00');
    payableAdjust($due, '700.00')->assertSessionHasNoErrors();

    $events = DB::table('notifications')->where('notifiable_id', $this->account->owner->id)->pluck('data')
        ->map(fn (string $data) => json_decode($data, true)['event']);

    expect($events->all())->toContain('wallet.due_adjusted');

    $this->actingAs($this->account->owner)->get(route('wallet.payables.show', $due->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('payable.amount.amount', '700.00')
            ->where('payable.adjusted', true)
            ->where('payable.entries.1.type_label', __('payables.entries.returned_by_staff'))
            ->where('payable.entries.1.by', null));
});

it('keeps every adjustment as it was written', function () {
    $due = payableAdjustDue('1000.00');
    payableAdjust($due, '800.00');

    expect(fn () => DB::table('partner_payable_adjustments')->update(['reason' => 'Something else entirely.']))
        ->toThrow(QueryException::class);
});
