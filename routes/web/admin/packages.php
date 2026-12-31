<?php

use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CouponReportController;
use App\Http\Controllers\Admin\IdentityAccessController;
use App\Http\Controllers\Admin\PackageAssignmentController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PackageDiscountController;
use App\Http\Controllers\Admin\PackageRemovalController;
use App\Http\Controllers\Admin\WholesaleProfitRuleController;
use Illuminate\Support\Facades\Route;

/*
 * Packages, assigning one, and locking a login.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Giving an account a package without a sale (§8.3, P1-40).
 *
 * Keyed on the account, because the business being given something is
 * the subject. Guarded by the **package** policy: writing a plan and
 * handing one out are different decisions.
 */
Route::post('accounts/{account}/package', PackageAssignmentController::class)
    ->name('accounts.assign-package');

// Taking a package away from a partner still being set up, so another can be
// assigned (D109). Never an activated partner's.
Route::delete('accounts/{account}/package', PackageRemovalController::class)
    ->name('accounts.remove-package');

Route::post('identities/{user}/lock', [IdentityAccessController::class, 'lock'])
    ->name('identities.lock');
Route::delete('identities/{user}/lock', [IdentityAccessController::class, 'unlock'])
    ->name('identities.unlock');

/*
 * The package catalogue (§8.1).
 *
 * Archived packages stay listed: a subscription, a payment and an
 * invoice all name the package they were for, so a catalogue that drops
 * retired plans makes "which plan were they on" unanswerable.
 */
Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
Route::post('packages', [PackageController::class, 'store'])->name('packages.store');
Route::patch('packages/{package}', [PackageController::class, 'update'])->name('packages.update');
Route::patch('packages/{package}/active', [PackageController::class, 'setActive'])
    ->name('packages.active');
Route::post('packages/{package}/archive', [PackageController::class, 'archive'])
    ->name('packages.archive');
// A new package started from this one, off sale until it is ready (D136).
Route::post('packages/{package}/copy', [PackageController::class, 'copy'])
    ->name('packages.copy');

/*
 * Coupon Management (D124): Banij's package and wholesale coupons, each on its
 * own tab. A package coupon is typed by a partner on the checkout after
 * choosing a package (D118). The old package list's address opens it.
 */
Route::get('package-coupons', [CouponController::class, 'legacy'])->name('package-coupons.index');
Route::get('coupons', [CouponController::class, 'index'])->name('coupons.index');
// Coupon reports (D124), before {coupon} so the word is not read as one.
Route::get('coupons/reports', [CouponReportController::class, 'show'])->name('coupons.reports');
Route::get('coupons/products', [CouponController::class, 'products'])->name('coupons.products');
Route::get('coupons/reports/export', [CouponReportController::class, 'export'])->name('coupons.reports.export');
// Wholesale profit protection (D124): before the {coupon} routes so the words are not read as one.
Route::put('coupons/profit-rules/general', [WholesaleProfitRuleController::class, 'general'])->name('coupons.profit-rules.general');
Route::post('coupons/profit-rules', [WholesaleProfitRuleController::class, 'store'])->name('coupons.profit-rules.store');
Route::delete('coupons/profit-rules/{rule:public_id}', [WholesaleProfitRuleController::class, 'destroy'])->name('coupons.profit-rules.destroy');
// Discounts on packages (D156), a tab of the same page: before {coupon} for the same reason.
Route::get('coupons/discounts', [PackageDiscountController::class, 'index'])->name('coupons.discounts.index');
Route::post('coupons/discounts', [PackageDiscountController::class, 'store'])->name('coupons.discounts.store');
Route::post('coupons/discounts/preview', [PackageDiscountController::class, 'preview'])->name('coupons.discounts.preview');
Route::delete('coupons/discounts/{package}', [PackageDiscountController::class, 'end'])->name('coupons.discounts.end');
Route::post('coupons', [CouponController::class, 'store'])->name('coupons.store');
Route::get('coupons/{coupon:public_id}', [CouponController::class, 'show'])->name('coupons.show');
Route::put('coupons/{coupon:public_id}', [CouponController::class, 'update'])->name('coupons.update');
Route::patch('coupons/{coupon:public_id}/active', [CouponController::class, 'toggle'])->name('coupons.toggle');
Route::post('coupons/{coupon:public_id}/archive', [CouponController::class, 'archive'])->name('coupons.archive');
Route::post('coupons/{coupon:public_id}/restore', [CouponController::class, 'restore'])->name('coupons.restore');
Route::post('coupons/{coupon:public_id}/assignments', [CouponController::class, 'assign'])->name('coupons.assign');
Route::delete('coupons/{coupon:public_id}/assignments/{assignment:public_id}', [CouponController::class, 'revoke'])
    ->scopeBindings()
    ->name('coupons.revoke');
