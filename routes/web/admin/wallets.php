<?php

use App\Http\Controllers\Admin\AccountWithdrawalController;
use App\Http\Controllers\Admin\DepositRuleController;
use App\Http\Controllers\Admin\PartnerPayableController;
use App\Http\Controllers\Admin\PaymentManualSettlementController;
use App\Http\Controllers\Admin\PaymentRefundController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\SupplierWalletAdjustmentController;
use App\Http\Controllers\Admin\WalletAdjustmentController;
use App\Http\Controllers\Admin\WalletController as AdminWalletController;
use App\Http\Controllers\Admin\WalletConversionController;
use App\Http\Controllers\Admin\WalletCreditRetryController;
use App\Http\Controllers\Admin\WithdrawalLimitsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Account wallets, manual money operations and withdrawals.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Account wallets and their ledgers (§23, §33.7, P2-8).
 *
 * Read-only behind `wallet.view`, and the same figures the account
 * holder sees on their own screen — so the two sides of a support call
 * are not looking at different money.
 */
/*
 * What accounts are required to deposit and keep (§24.1, P2-11, P2-12).
 *
 * Separate from the wallets themselves, and behind a different
 * permission: reading what a business holds and deciding what every
 * business must hold are different jobs.
 */
Route::get('deposit-rules', [DepositRuleController::class, 'index'])
    ->name('deposit-rules.index');
Route::post('deposit-rules', [DepositRuleController::class, 'store'])
    ->name('deposit-rules.store');
Route::post('deposit-rules/{rule}/close', [DepositRuleController::class, 'close'])
    ->name('deposit-rules.close');

/*
 * Platform-default withdrawal limits, and a per-owner override on
 * either side (§27, D25) -- gated on `withdrawal.manage_settings`,
 * which no seeded role holds today by design (WithdrawalApprover
 * holds every other withdrawal permission but deliberately not this
 * one); reachable by Super Admin until an administrator decides who
 * else should hold it.
 */
Route::get('withdrawal-limits', [WithdrawalLimitsController::class, 'index'])
    ->name('withdrawal-limits.index');
Route::put('withdrawal-limits/account', [WithdrawalLimitsController::class, 'updateAccountDefault'])
    ->name('withdrawal-limits.account.update');
Route::put('withdrawal-limits/vendor', [WithdrawalLimitsController::class, 'updateSupplierDefault'])
    ->name('withdrawal-limits.supplier.update');
Route::post('withdrawal-limits/account/override', [WithdrawalLimitsController::class, 'updateAccountOverride'])
    ->name('withdrawal-limits.account.override');
Route::post('withdrawal-limits/vendor/override', [WithdrawalLimitsController::class, 'updateSupplierOverride'])
    ->name('withdrawal-limits.supplier.override');

Route::get('wallets', [AdminWalletController::class, 'index'])
    ->name('wallets.index');
Route::get('wallets/{wallet}', [AdminWalletController::class, 'show'])
    ->name('wallets.show');
Route::get('wallets/{wallet}/statement.csv', [AdminWalletController::class, 'export'])
    ->name('wallets.download');
Route::get('wallets/{wallet}/transactions/{transaction}', [AdminWalletController::class, 'transaction'])
    ->name('wallets.transactions.show');

// What Partners owe for sales below their wholesale price (D72) and dues added by hand (D122), with `wallet.view`.
Route::get('partner-payables', [PartnerPayableController::class, 'index'])->name('partner-payables.index');
Route::get('partner-payables/{payable}', [PartnerPayableController::class, 'show'])->name('partner-payables.show');

// A due added by hand (D122): `wallet.adjust_wallet` and a confirmed password.
Route::post('partner-payables', [PartnerPayableController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('partner-payables.store');
// Any payable adjusted or cancelled (D126): the same guard, after a preview that writes nothing.
Route::post('partner-payables/{payable}/adjustment-preview', [PartnerPayableController::class, 'preview'])
    ->name('partner-payables.preview');
Route::post('partner-payables/{payable}/adjust', [PartnerPayableController::class, 'adjust'])
    ->middleware(RequirePassword::class)
    ->name('partner-payables.adjust');
Route::post('partner-payables/{payable}/cancel', [PartnerPayableController::class, 'cancel'])
    ->middleware(RequirePassword::class)
    ->name('partner-payables.cancel');

/*
 * The two operations where a person, rather than an event, decides a
 * balance should change (§23.2, §32.2).
 *
 * Behind a freshly confirmed password on top of the panel's two-factor
 * requirement: a session left open on a shared desk must not be able to
 * post money. Each also carries its own permission and a mandatory
 * reason, and neither edits anything — both write new entries.
 */
/*
 * Confirmed money that never reached the wallet it was paid into
 * (P2-19). Behind the adjustment permission, because moving money into a
 * wallet by hand is an adjustment in everything but name — and
 * idempotent on the payment's reference, so pressing it twice cannot pay
 * anybody twice.
 */
Route::post('payments/{payment}/wallet-credit', [WalletCreditRetryController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('payments.wallet-credit');

/*
 * Marking a payment paid by hand when the gateway's confirmation never
 * landed. Behind `payment.settle_manually`, a freshly confirmed password,
 * two-factor and a reason; the gateway is asked first and the override is
 * an explicit, audited choice.
 */
Route::post('payments/{payment}/manual-settlement', [PaymentManualSettlementController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('payments.manual-settlement');

/*
 * Sending an approved refund to the gateway (§26.3, P2-31).
 *
 * Separate from approving it: D17 makes the refund a decision, and this
 * is the moment that decision becomes money leaving the platform.
 * Behind the reversal permission rather than the payment one, because
 * looking at a payment and undoing it are different jobs.
 */
Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
Route::get('refunds/{refund}', [RefundController::class, 'show'])->name('refunds.show');
Route::post('refunds/{refund}/decision', [RefundController::class, 'decide'])->name('refunds.decide');

Route::post('refunds/{refund}/reopening', [RefundController::class, 'reopen'])->name('refunds.reopen');

// Given back outside Banij, and recorded (D75): the same guard as sending it.
Route::post('refunds/{refund}/record', [RefundController::class, 'record'])
    ->middleware(RequirePassword::class)
    ->name('refunds.record');

Route::post('refunds/{refund}/process', [PaymentRefundController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('refunds.process');

Route::post('wallets/{wallet}/adjustments', [WalletAdjustmentController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('wallets.adjustments.store');
Route::post('wallets/{wallet}/transactions/{transaction}/reversal', [WalletAdjustmentController::class, 'reverse'])
    ->middleware(RequirePassword::class)
    ->name('wallets.reversals.store');

// Platform credit into withdrawable money (D-new): its own permission.
Route::post('wallets/{wallet}/conversions', [WalletConversionController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('wallets.conversions.store');

// The same two jobs on a Supplier's wallet: a manual top-up (or taking
// money back), and converting platform credit to withdrawable money.
Route::post('vendor-wallets/{wallet}/adjustments', [SupplierWalletAdjustmentController::class, 'adjust'])
    ->middleware(RequirePassword::class)
    ->name('supplier-wallets.adjustments.store');
Route::post('vendor-wallets/{wallet}/conversions', [SupplierWalletAdjustmentController::class, 'convert'])
    ->middleware(RequirePassword::class)
    ->name('supplier-wallets.conversions.store');

// Client/Partner withdrawals (§27).
Route::get('account-withdrawals', [AccountWithdrawalController::class, 'index'])->name('account-withdrawals.index');
Route::get('account-withdrawals/{withdrawal}', [AccountWithdrawalController::class, 'show'])->name('account-withdrawals.show');
// The full account to transfer to: staff who pay, while it is being paid; each look audited.
Route::get('account-withdrawals/{withdrawal}/payout-details', [AccountWithdrawalController::class, 'payoutDetails'])
    ->middleware('throttle:30,1')
    ->name('account-withdrawals.payout-details');
Route::post('account-withdrawals/{withdrawal}/approve', [AccountWithdrawalController::class, 'approve'])->name('account-withdrawals.approve');
Route::post('account-withdrawals/{withdrawal}/reject', [AccountWithdrawalController::class, 'reject'])->name('account-withdrawals.reject');
Route::post('account-withdrawals/{withdrawal}/process', [AccountWithdrawalController::class, 'process'])->name('account-withdrawals.process');
Route::post('account-withdrawals/{withdrawal}/paid', [AccountWithdrawalController::class, 'markPaid'])
    ->middleware(RequirePassword::class)
    ->name('account-withdrawals.paid');
Route::post('account-withdrawals/{withdrawal}/failed', [AccountWithdrawalController::class, 'markFailed'])->name('account-withdrawals.failed');
