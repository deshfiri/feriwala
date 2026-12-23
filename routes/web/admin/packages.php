<?php

use App\Http\Controllers\Admin\IdentityAccessController;
use App\Http\Controllers\Admin\PackageAssignmentController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PackageRemovalController;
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
