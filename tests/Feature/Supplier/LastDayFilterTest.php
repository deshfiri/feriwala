<?php

use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Withdrawal\Actions\RequestAccountWithdrawal;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A list narrowed by days shows the whole of the last day, not only its first second.
 * Everything here happened at 08:00 on 1 November 2026.
 */

beforeEach(function () {
    platformFeeWorld();
    $this->vendor = Supplier::factory()->create();
    $this->staff = vendorPayStaff();
    $this->commitment = vendorPayCollected($this->vendor, $this->staff, '1000.00');
    vendorPayCheck(4, 4);
});

it('shows staff what happened on the last day of the days chosen', function (string $route, string $list) {
    vendorFeeWithdraw($this->vendor, '1000.00');

    $rows = fn (string $to): int => count($this->actingAs($this->admin, 'web')
        ->get(route($route, ['date_from' => '2026-10-01', 'date_to' => $to]))
        ->assertOk()
        ->inertiaProps($list.'.data'));

    expect($rows('2026-11-01'))->toBe(1)
        ->and($rows('2026-10-31'))->toBe(0);
})->with([
    'vendor payables' => ['admin.supplier-payables.index', 'payables'],
    'vendor withdrawals' => ['admin.supplier-withdrawals.index', 'withdrawals'],
]);

it('shows staff a partner\'s withdrawal asked for on the last day', function () {
    lastDayPartnerWithdrawal();

    foreach (['2026-11-01' => 1, '2026-10-31' => 0] as $to => $rows) {
        $this->actingAs($this->admin, 'web')
            ->get(route('admin.account-withdrawals.index', ['date_from' => '2026-10-01', 'date_to' => $to]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('withdrawals.data', $rows));
    }

    expect(AccountWithdrawal::query()->sole()->requested_at->toDateTimeString())->toBe('2026-11-01 08:00:00');
});

it('shows a vendor their wallet movements of the last day', function () {
    foreach (['2026-11-01' => true, '2026-10-31' => false] as $to => $any) {
        $entries = $this->actingAs($this->vendor, 'supplier')
            ->get(route('supplier.wallet.transactions', ['date_from' => '2026-10-01', 'date_to' => $to]))
            ->assertOk()
            ->inertiaProps('entries.data');

        expect($entries !== [])->toBe($any);
    }
});

/** The partner asks for ৳500 of their wallet. */
function lastDayPartnerWithdrawal(): void
{
    $wallet = app(OpenWallet::class)->handle(test()->account);
    app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, platformFeeTaka('1000.00'), new PostingContext(source: 'test', description: 'Sales'));
    $method = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::BusinessAccount,
        ownerId: test()->account->id,
        type: PayoutMethodType::Bkash,
        label: 'bKash',
        details: ['account_holder_name' => 'Test', 'account_number' => '01711112222'],
    );
    app(RequestAccountWithdrawal::class)->handle(test()->account, $wallet->refresh(), $method, platformFeeTaka('500.00'), 'last-day-test');
}
