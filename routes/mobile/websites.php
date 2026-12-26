<?php

use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteCategoryController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteIntegrationController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteMessageController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteOrderController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteProductController;
use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * The account's own dedicated websites (§16). Self-scoped through the signed-in
 * person's account: no account in any URL, and a website is found among this
 * account's or not at all. Closed until the business is activated. Neither the
 * web routes nor these carry an `entitled:` gate — the allowance is answered by
 * RequestWebsite itself. Gateway return pages are web-only and not ported.
 */
Route::middleware('mobile.activated')->prefix('websites')->name('websites.')->group(function () {
    Route::get('/', [WebsiteController::class, 'index'])->name('index');
    Route::post('/', [WebsiteController::class, 'store'])->name('store');
    Route::get('create', [WebsiteController::class, 'create'])->name('create');
    Route::get('{website}', [WebsiteController::class, 'show'])->name('show');
    Route::post('{website}/charges/{charge}/payment', [WebsiteController::class, 'payCharge'])->name('charges.pay');
    Route::put('{website}/maintenance', [WebsiteController::class, 'updateMaintenance'])->name('maintenance.update');

    Route::get('{website}/settings', [WebsiteSettingsController::class, 'show'])->middleware('restricted:website_management')->name('settings.show');
    Route::put('{website}/settings', [WebsiteSettingsController::class, 'update'])->middleware('restricted:website_management')->name('settings.update');
    Route::put('{website}/settings/sms-verification', [WebsiteSettingsController::class, 'updateSmsVerification'])->middleware('restricted:website_management')->name('settings.sms-verification.update');
    Route::put('{website}/settings/social', [WebsiteSettingsController::class, 'updateSocial'])->middleware('restricted:website_management')->name('settings.social.update');
    // What the shop tells its customers, by email and SMS (D42).
    Route::put('{website}/notifications', [WebsiteSettingsController::class, 'updateNotifications'])->middleware('restricted:website_management')->name('notifications.update');
    Route::post('{website}/settings/{asset}', [WebsiteSettingsController::class, 'updateImage'])
        ->whereIn('asset', ['logo', 'banner', 'favicon'])
        ->middleware('restricted:website_management')
        ->name('settings.image.update');
    Route::delete('{website}/settings/{asset}', [WebsiteSettingsController::class, 'destroyImage'])
        ->whereIn('asset', ['logo', 'banner', 'favicon'])
        ->middleware('restricted:website_management')
        ->name('settings.image.destroy');

    Route::get('{website}/products', [WebsiteProductController::class, 'index'])->name('products.index');
    Route::post('{website}/products', [WebsiteProductController::class, 'store'])->middleware('restricted:product_management')->name('products.store');
    Route::patch('{website}/products/{selection}', [WebsiteProductController::class, 'update'])->middleware('restricted:product_management')->name('products.update');
    Route::put('{website}/products/{selection}/publication', [WebsiteProductController::class, 'updatePublication'])->name('products.publication.update');
    Route::delete('{website}/products/{selection}', [WebsiteProductController::class, 'destroy'])->middleware('restricted:product_management')->name('products.destroy');

    Route::get('{website}/categories', [WebsiteCategoryController::class, 'index'])->name('categories.index');

    // Messages customers left on the storefront's contact page.
    Route::get('{website}/messages', [WebsiteMessageController::class, 'index'])->name('messages.index');
    Route::patch('{website}/messages/{message}', [WebsiteMessageController::class, 'update'])->name('messages.update');
    Route::delete('{website}/messages/{message}', [WebsiteMessageController::class, 'destroy'])->name('messages.destroy');

    Route::get('{website}/orders', [WebsiteOrderController::class, 'index'])->name('orders.index');
    Route::get('{website}/orders/{order}', [WebsiteOrderController::class, 'show'])->name('orders.show');
    Route::post('{website}/orders/{order}/cancellation', [WebsiteOrderController::class, 'cancel'])->middleware('restricted:order_modification')->name('orders.cancellation.store');
    Route::post('{website}/orders/{order}/returns', [WebsiteOrderController::class, 'requestReturn'])->name('orders.returns.store');
    Route::post('{website}/orders/{order}/returns/{return}/cancellation', [WebsiteOrderController::class, 'cancelReturn'])->name('orders.returns.cancellation.store');

    Route::get('{website}/integration', [WebsiteIntegrationController::class, 'show'])->middleware('restricted:website_management')->name('integration.show');
    Route::post('{website}/deliveries/{delivery}/retry', [WebsiteIntegrationController::class, 'retryDelivery'])->middleware('restricted:website_management')->name('deliveries.retry');
    Route::post('{website}/sync', [WebsiteIntegrationController::class, 'syncNow'])->middleware('restricted:website_management')->name('sync.store');
});
