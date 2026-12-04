<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Withdrawal\Actions\RequestAccountWithdrawal;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;

/*
 * The full account a withdrawal is paid to, for staff making the transfer:
 * only to those who may release payments, only while it is being paid, never
 * once the partner has changed the account, and every look audited.
 */
beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->wallet = app(OpenWallet::class)->handle(testBusinessAccount(AccountStatus::Active));
    app(WalletService::class)->credit(
        $this->wallet,
        LedgerTransactionType::SalesCredit,
        Money::fromDecimal('1000.00', Currency::BDT),
        new PostingContext(source: 'test', description: 'Opening top-up'),
    );
    $this->account = $this->wallet->businessAccount;
    $this->branch = payoutTestBankBranch();

    $this->method = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::BusinessAccount,
        ownerId: $this->account->id,
        type: PayoutMethodType::BankAccount,
        label: 'Primary bank',
        details: ['account_holder_name' => 'Karim Traders', 'account_number' => '123456789012', 'account_type' => 'savings'],
        bdBankId: $this->branch->bank_id,
        bdBankBranchId: $this->branch->id,
    );

    $this->withdrawal = app(RequestAccountWithdrawal::class)->handle(
        $this->account, $this->wallet->refresh(), $this->method, Money::fromDecimal('500.00', Currency::BDT), 'payout-details-test',
    );

    $this->approver = testPlatformStaff(PlatformRole::WithdrawalApprover);
});

function payoutDetailsUrl(AccountWithdrawal $withdrawal): string
{
    return route('admin.account-withdrawals.payout-details', $withdrawal->public_id);
}

function approveForPayout(AccountWithdrawal $withdrawal, $staff): void
{
    test()->actingAs($staff)->post(route('admin.account-withdrawals.approve', $withdrawal->public_id))->assertRedirect();
}

it('shows the whole bank account while the withdrawal is approved, and audits the look', function () {
    approveForPayout($this->withdrawal, $this->approver);

    $response = $this->actingAs($this->approver)->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertOk()
        ->assertJsonPath('account.type', 'bank_account')
        ->assertJsonPath('account.account_holder_name', 'Karim Traders')
        ->assertJsonPath('account.account_number', '123456789012')
        ->assertJsonPath('account.account_type', 'Savings')
        ->assertJsonPath('account.bank_name', $this->branch->bank->name)
        ->assertJsonPath('account.branch_name', 'Head Office')
        ->assertJsonPath('account.district', 'Dhaka')
        ->assertJsonPath('account.routing_number', '001120100');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $log = AuditLog::query()->where('action', 'account_withdrawal.payout_details_viewed')->sole();
    expect($log->actor_id)->toBe($this->approver->id)
        ->and($log->is_sensitive)->toBeTrue()
        ->and(json_encode($log->toArray()))->not->toContain('123456789012');
});

it('still shows it while processing', function () {
    approveForPayout($this->withdrawal, $this->approver);
    $this->actingAs($this->approver)->post(route('admin.account-withdrawals.process', $this->withdrawal->public_id));

    $this->actingAs($this->approver)->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertOk()
        ->assertJsonPath('account.account_number', '123456789012');
});

it('refuses before approval, and after rejection, without auditing', function () {
    $this->actingAs($this->approver)->getJson(payoutDetailsUrl($this->withdrawal))->assertStatus(409);

    $this->actingAs($this->approver)->post(route('admin.account-withdrawals.reject', $this->withdrawal->public_id), [
        'reason' => 'Payout details could not be verified.',
    ]);

    $this->actingAs($this->approver)->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertStatus(409)
        ->assertJsonPath('message', __('withdrawal.admin.details_unavailable'));

    expect(AuditLog::query()->where('action', 'account_withdrawal.payout_details_viewed')->exists())->toBeFalse();
});

it('refuses staff who may not release payments', function () {
    approveForPayout($this->withdrawal, $this->approver);

    $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager))
        ->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertForbidden();

    $this->actingAs($this->account->owner)
        ->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertForbidden();
});

it('refuses once the partner has changed the account since asking', function () {
    approveForPayout($this->withdrawal, $this->approver);

    app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::BusinessAccount,
        ownerId: $this->account->id,
        type: PayoutMethodType::BankAccount,
        label: 'Primary bank',
        details: ['account_holder_name' => 'Someone Else', 'account_number' => '999988887777', 'account_type' => 'current'],
        bdBankId: $this->branch->bank_id,
        bdBankBranchId: $this->branch->id,
        existing: PayoutMethod::query()->findOrFail($this->method->id),
    );

    $this->actingAs($this->approver)->getJson(payoutDetailsUrl($this->withdrawal))
        ->assertStatus(409)
        ->assertJsonMissing(['account_number' => '999988887777']);
});

it('shows the whole bKash number for a mobile wallet payout', function () {
    $bkash = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::BusinessAccount,
        ownerId: $this->account->id,
        type: PayoutMethodType::Bkash,
        label: 'bKash',
        details: ['account_holder_name' => 'Karim', 'account_number' => '01711112222'],
    );
    $withdrawal = app(RequestAccountWithdrawal::class)->handle(
        $this->account, $this->wallet->refresh(), $bkash, Money::fromDecimal('500.00', Currency::BDT), 'payout-details-test:bkash',
    );
    approveForPayout($withdrawal, $this->approver);

    $this->actingAs($this->approver)->getJson(payoutDetailsUrl($withdrawal))
        ->assertOk()
        ->assertJsonPath('account.type', 'bkash')
        ->assertJsonPath('account.account_number', '01711112222')
        ->assertJsonPath('account.bank_name', null);
});
