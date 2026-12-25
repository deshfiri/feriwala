<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Account\DashboardController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Account\NotificationController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Account\ProfileController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Account\SecurityController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Verification\SupplierEmailVerificationController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Verification\SupplierMobileVerificationController;
use Illuminate\Support\Facades\Route;

/*
 * The Supplier's own account (D25). Open in every status, exactly as the web's
 * `auth:supplier` group: a supplier still in review needs its landing screen,
 * notifications, profile and verification. No `mobile.operational` gate here.
 */

// The landing screen (P13-1). `snapshot: null` until operational.
Route::get('dashboard', DashboardController::class)->name('dashboard');

Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
Route::post('notifications/read', [NotificationController::class, 'markAllRead'])->name('notifications.read');
Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read-one');

Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
Route::put('security/password', [SecurityController::class, 'updatePassword'])->name('security.password.update');

// No account-deletion routes: a Supplier cannot remove itself (config/accounts.php).

// Email and mobile verification. The signed link in the email stays web-only.
Route::get('verification', [SupplierEmailVerificationController::class, 'show'])->name('verification.show');
Route::post('verification/email', [SupplierEmailVerificationController::class, 'send'])->middleware('throttle:6,1')->name('verification.email.send');
Route::get('verification/mobile', [SupplierMobileVerificationController::class, 'show'])->name('verification.mobile.show');
Route::post('verification/mobile/code', [SupplierMobileVerificationController::class, 'send'])->middleware('throttle:3,1,mobile-supplier-sms-code')->name('verification.mobile.send');
Route::post('verification/mobile', [SupplierMobileVerificationController::class, 'verify'])->middleware('throttle:10,1,mobile-supplier-sms-verify')->name('verification.mobile.verify');
