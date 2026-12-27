<?php

use App\Http\Controllers\Admin\CustomerHistoryController as AdminCustomerHistoryController;
use App\Http\Controllers\Admin\DeliveryChargeController;
use App\Http\Controllers\Admin\DeliverySettingsController;
use App\Http\Controllers\Admin\DeliveryZoneController;
use App\Http\Controllers\Admin\FeatureRestrictionController;
use App\Http\Controllers\Admin\FraudProtectionController;
use Illuminate\Support\Facades\Route;

/*
 * Fraud protection, delivery charges, zones and customer history.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Delivery-charge configuration (beta-critical batch, Commit 2) --
 * its own `delivery_settings.*` permissions, never a courier or
 * order ability.
 */
/*
 * Fraud protection (D47): risky orders, the lists, the checks, the courier
 * services asked about customers, and each website's SMS code.
 */
Route::get('fraud-protection', [FraudProtectionController::class, 'index'])->name('fraud-protection.index');
Route::put('fraud-protection/settings', [FraudProtectionController::class, 'update'])->name('fraud-protection.settings.update');
Route::put('fraud-protection/rules', [FraudProtectionController::class, 'updateRules'])->name('fraud-protection.rules.update');
Route::put('fraud-protection/couriers/{provider}', [FraudProtectionController::class, 'updateCourier'])->name('fraud-protection.couriers.update');
Route::post('fraud-protection/couriers/{provider}/test', [FraudProtectionController::class, 'testCourier'])
    ->middleware('throttle:6,1')
    ->name('fraud-protection.couriers.test');
Route::post('fraud-protection/entries', [FraudProtectionController::class, 'storeEntry'])->name('fraud-protection.entries.store');
Route::delete('fraud-protection/entries/{entry}', [FraudProtectionController::class, 'destroyEntry'])->name('fraud-protection.entries.destroy');
Route::put('fraud-protection/websites/{website}', [FraudProtectionController::class, 'updateWebsite'])->name('fraud-protection.websites.update');

// A customer's history, opened from their order (D47).
Route::get('orders/{order}/customer-history', [AdminCustomerHistoryController::class, 'show'])->name('orders.customer-history.show');
Route::post('orders/{order}/customer-history/check', [AdminCustomerHistoryController::class, 'check'])->name('orders.customer-history.check');
Route::post('orders/{order}/customer-history/list', [AdminCustomerHistoryController::class, 'list'])->name('orders.customer-history.list');
Route::post('orders/{order}/customer-history/hold', [AdminCustomerHistoryController::class, 'hold'])->name('orders.customer-history.hold');
Route::post('orders/{order}/customer-history/release', [AdminCustomerHistoryController::class, 'release'])->name('orders.customer-history.release');
Route::post('orders/{order}/customer-history/reject', [AdminCustomerHistoryController::class, 'reject'])->name('orders.customer-history.reject');

Route::get('delivery-settings', [DeliverySettingsController::class, 'index'])
    ->name('delivery-settings.index');
Route::patch('delivery-settings', [DeliverySettingsController::class, 'update'])
    ->name('delivery-settings.update');
Route::post('delivery-settings/rules', [DeliverySettingsController::class, 'storeRule'])
    ->name('delivery-settings.rules.store');
Route::post('delivery-settings/rules/{rule}/close', [DeliverySettingsController::class, 'closeRule'])
    ->name('delivery-settings.rules.close');

// Which delivery zone every district and area is in (D46).
Route::get('delivery-settings/areas', [DeliveryZoneController::class, 'areas'])
    ->name('delivery-zones.areas');
Route::post('delivery-settings/areas', [DeliveryZoneController::class, 'store'])
    ->name('delivery-zones.areas.store');
Route::post('delivery-settings/areas/zone', [DeliveryZoneController::class, 'zoneAreas'])
    ->name('delivery-zones.areas.zone');
Route::post('delivery-settings/areas/accept', [DeliveryZoneController::class, 'accept'])
    ->name('delivery-zones.areas.accept');
Route::patch('delivery-settings/areas/{area}', [DeliveryZoneController::class, 'update'])
    ->whereNumber('area')->name('delivery-zones.areas.update');
Route::post('delivery-settings/districts/zone', [DeliveryZoneController::class, 'zoneDistricts'])
    ->name('delivery-zones.districts.zone');

/*
 * The customer delivery charge of each zone (D37, D46), the extra per
 * kilogram and the flat wholesale charge: shown on Delivery settings,
 * saved here under the billing permission Admin → Billing already uses
 * for the same rows. The old page sends people to Delivery settings.
 */
Route::get('delivery-charges', [DeliveryChargeController::class, 'index'])
    ->name('delivery-charges.index');
Route::post('delivery-charges', [DeliveryChargeController::class, 'store'])
    ->name('delivery-charges.store');
Route::patch('delivery-charges/weight', [DeliveryChargeController::class, 'weight'])
    ->name('delivery-charges.weight');
Route::delete('delivery-charges/{rule}', [DeliveryChargeController::class, 'destroy'])
    ->name('delivery-charges.destroy');

// Restricting the customer on an order, Banij-wide by their number (D137).
Route::post('orders/{order}/customer-restrictions', [FeatureRestrictionController::class, 'storeForCustomer'])->name('orders.customer-restrictions.store');
Route::put('orders/{order}/customer-restrictions/{restriction}', [FeatureRestrictionController::class, 'updateForCustomer'])->name('orders.customer-restrictions.update');
Route::post('orders/{order}/customer-restrictions/remove', [FeatureRestrictionController::class, 'removeForCustomer'])->name('orders.customer-restrictions.remove');
