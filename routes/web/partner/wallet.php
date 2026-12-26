<?php

use App\Http\Controllers\BankLookupController;
use App\Http\Controllers\Erp\AccountWithdrawalController as ErpAccountWithdrawalController;
use App\Http\Controllers\Erp\AddressController;
use App\Http\Controllers\Erp\PartnerPayableController;
use App\Http\Controllers\Erp\PayoutMethodController as ErpPayoutMethodController;
use App\Http\Controllers\Erp\WalletController;
use App\Http\Controllers\Erp\WalletTopUpController;
use App\Http\Controllers\LocationLookupController;
use Illuminate\Support\Facades\Route;

/*
 * Wallet, top-ups, addresses, payout methods and withdrawals.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The account's own wallet and statement (§23, §33.7, P2-8).
 *
 * Not on the §5.4 allow-list, deliberately: a wallet opens with the
 * activation, so before that there is nothing to show and the funnel
 * gate turns the visitor back to onboarding rather than to an empty
 * screen that looks broken.
 *
 * Self-scoped — the wallet is reached through the membership, so no
 * identifier appears in any of these URLs (§31.3).
 */
Route::get('wallet', [WalletController::class, 'show'])->name('wallet.show');

// The header's quick look: one figure, fetched only when asked for and
// never part of the page source. Scoped to the signed-in account.
Route::get('wallet/quick-view', [WalletController::class, 'quickView'])
    ->name('wallet.quick-view');

/*
 * Putting money in (§24, §26.3, P2-19).
 *
 * The amount is the only thing the browser sends; everything else — what
 * it would do, which purpose it is, what it may not be less than — comes
 * back from the server. Settlement stays where it is: the gateway hands
 * off to the same return and IPN endpoints the checkout uses, and
 * SettlePayment remains the only thing that decides a payment was made.
 */
Route::get('wallet/top-up', [WalletTopUpController::class, 'create'])
    ->name('wallet.top-up.create');
Route::post('wallet/top-up', [WalletTopUpController::class, 'store'])
    ->name('wallet.top-up.store');
// "Pay now" on everything owed: the wallet first, the rest online (2026-12-18).
Route::post('wallet/owed/pay', [WalletTopUpController::class, 'payOwed'])
    ->middleware('throttle:30,1')
    ->name('wallet.owed.pay');
// Where the gateway's return lands for a top-up: what happened to this
// payment, read from the payment itself. Self-scoped in the controller.
Route::get('wallet/top-up/{payment}', [WalletTopUpController::class, 'result'])
    ->name('wallet.top-up.result');

// `download` rather than `export`: the generated TypeScript helper takes
// its name from the last segment, and `export` is a reserved word there.
Route::get('wallet/statement.csv', [WalletController::class, 'export'])
    ->name('wallet.download');
Route::get('wallet/transactions/{transaction}', [WalletController::class, 'transaction'])
    ->name('wallet.transactions.show');

/*
 * What the account owes for sales below their wholesale price (D72), and paying
 * it from the wallet. Paying online is a top-up: what is owed is taken from the
 * money as it arrives.
 */
Route::get('wallet/payables', [PartnerPayableController::class, 'index'])->name('wallet.payables.index');
Route::post('wallet/payables/pay', [PartnerPayableController::class, 'pay'])
    ->middleware('throttle:30,1')
    ->name('wallet.payables.pay-all');
Route::get('wallet/payables/{payable}', [PartnerPayableController::class, 'show'])->name('wallet.payables.show');
Route::post('wallet/payables/{payable}/pay', [PartnerPayableController::class, 'pay'])
    ->middleware('throttle:30,1')
    ->name('wallet.payables.pay');

/*
 * The account's own business/operational address book (§31.3,
 * Location Directory + Shared Address module). Self-scoped through
 * the signed-in person's own account, the same as the wallet above —
 * no address appears in any URL, and one is found among this
 * account's or not at all.
 */
Route::prefix('addresses')->name('addresses.')->group(function () {
    Route::get('/', [AddressController::class, 'index'])->name('index');
    Route::post('/', [AddressController::class, 'store'])->name('store');
    Route::put('{address}', [AddressController::class, 'update'])->name('update');
    Route::post('{address}/default', [AddressController::class, 'setDefault'])->name('default');
    Route::post('{address}/archive', [AddressController::class, 'archive'])->name('archive');
    Route::delete('{address}', [AddressController::class, 'destroy'])->name('destroy');
});

// The Bangladesh location directory's cached child lookups, behind
// the address book's cascading Division/District/Upazila/Union
// selects (§39). Reference data, so no owner scoping applies.
Route::get('locations/districts', [LocationLookupController::class, 'districts'])->name('locations.districts');
Route::get('locations/areas', [LocationLookupController::class, 'areas'])->name('locations.areas');
Route::get('locations/divisions', [LocationLookupController::class, 'divisions'])->name('locations.divisions');
Route::get('locations/{type}/{sourceId}/children', [LocationLookupController::class, 'children'])->name('locations.children');

/*
 * A `BusinessAccount`'s own payout methods (Shared Payout Methods
 * batch, D25, P13-24) — self-scoped the same way `addresses` above
 * is, no method appears in any URL that isn't this account's own.
 */
Route::prefix('payout-methods')->name('payout-methods.')->group(function () {
    Route::get('/', [ErpPayoutMethodController::class, 'index'])->name('index');
    Route::post('/', [ErpPayoutMethodController::class, 'store'])->name('store');
    Route::put('{method}', [ErpPayoutMethodController::class, 'update'])->name('update');
    Route::post('{method}/default', [ErpPayoutMethodController::class, 'setDefault'])->name('default');
    Route::post('{method}/archive', [ErpPayoutMethodController::class, 'archive'])->name('archive');
});

// The bank directory's cached Bank -> Branch lookup, behind the bank
// payout-method form. Reference data, so no owner scoping applies.
Route::get('banks', [BankLookupController::class, 'banks'])->name('banks.index');
Route::get('banks/{bankCode}/branches', [BankLookupController::class, 'branches'])->name('banks.branches');

/*
 * A `BusinessAccount`'s own withdrawal requests (§27) — self-scoped
 * the same way `payout-methods` above is, no withdrawal appears in
 * any URL that isn't this account's own.
 */
Route::prefix('withdrawals')->name('withdrawals.')->group(function () {
    Route::get('/', [ErpAccountWithdrawalController::class, 'index'])->name('index');
    Route::get('create', [ErpAccountWithdrawalController::class, 'create'])->middleware('restricted:wallet_withdrawal,erp/withdrawals/create')->name('create');
    Route::post('/', [ErpAccountWithdrawalController::class, 'store'])->middleware('restricted:wallet_withdrawal')->name('store');
    Route::get('{withdrawal}', [ErpAccountWithdrawalController::class, 'show'])->name('show');
});
