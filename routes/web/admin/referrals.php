<?php

use App\Http\Controllers\Admin\AccountVerificationSettingsController;
use App\Http\Controllers\Admin\ProductDeletionSettingsController;
use App\Http\Controllers\Admin\ReferralChainController;
use App\Http\Controllers\Admin\ReferralCommissionController;
use App\Http\Controllers\Admin\ReferralSettingsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Referrals, account verification and product deletion settings.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The multi-level referral configuration (§25.4.1, D24, P7-12, P7-44).
 * Seen with `referral.view_settings`, changed with
 * `referral.manage_settings`. Plan versions are opened and closed,
 * never edited.
 */
Route::get('referral-settings', [ReferralSettingsController::class, 'index'])
    ->name('referral-settings.index');
Route::post('referral-settings/switch', [ReferralSettingsController::class, 'toggle'])
    ->name('referral-settings.switch');
Route::post('referral-settings/plans', [ReferralSettingsController::class, 'store'])
    ->name('referral-settings.plans.store');
Route::post('referral-settings/plans/{plan}/close', [ReferralSettingsController::class, 'close'])
    ->name('referral-settings.plans.close');

/*
 * Whether mobile verification is a required onboarding step at all
 * (§5.1) -- `account.view`/`account.manage_settings`.
 */
Route::get('account-verification-settings', [AccountVerificationSettingsController::class, 'index'])
    ->name('account-verification-settings.index');
Route::put('account-verification-settings', [AccountVerificationSettingsController::class, 'update'])
    ->name('account-verification-settings.update');

/*
 * Which product statuses may be deleted -- `catalog.view` to see,
 * `catalog.manage_settings` to change.
 */
Route::get('product-deletion-settings', [ProductDeletionSettingsController::class, 'index'])
    ->name('product-deletion-settings.index');
Route::put('product-deletion-settings', [ProductDeletionSettingsController::class, 'update'])
    ->name('product-deletion-settings.update');

/*
 * Platform-wide referral commissions and chains (D24, P7-44). Seen
 * with `referral.view`; taking commission back needs
 * `referral.reverse_transaction` and a freshly confirmed password;
 * attaching a referrer needs `referral.edit`.
 */
Route::get('referral-commissions', [ReferralCommissionController::class, 'index'])
    ->name('referral-commissions.index');
Route::get('referral-events/{event}', [ReferralCommissionController::class, 'event'])
    ->name('referral-events.show');
Route::post('referral-commissions/{commission}/reversal', [ReferralCommissionController::class, 'reverseCommission'])
    ->middleware(RequirePassword::class)
    ->name('referral-commissions.reverse');
Route::post('referral-events/{event}/reversal', [ReferralCommissionController::class, 'reverseEvent'])
    ->middleware(RequirePassword::class)
    ->name('referral-events.reverse');
Route::get('referral-chains', [ReferralChainController::class, 'show'])
    ->name('referral-chains.show');
Route::post('referral-chains/{account}/referrer', [ReferralChainController::class, 'attach'])
    ->name('referral-chains.attach');
