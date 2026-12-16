<?php

use App\Domain\Website\WebsiteSections;
use App\Http\Controllers\Erp\ExternalStoreController;
use App\Http\Controllers\Erp\WebsiteContactMessageController;
use App\Http\Controllers\Erp\WebsiteController;
use App\Http\Controllers\Erp\WebsiteCouponController;
use App\Http\Controllers\Erp\WebsiteHomeController;
use App\Http\Controllers\Erp\WebsiteIntegrationController;
use App\Http\Controllers\Erp\WebsiteMarketingController;
use App\Http\Controllers\Erp\WebsiteOrderController;
use App\Http\Controllers\Erp\WebsiteProductController;
use App\Http\Controllers\Erp\WebsiteSettingsController;
use App\Http\Controllers\Erp\WebsiteShortcutController as ErpWebsiteShortcutController;
use App\Http\Controllers\Erp\WebsiteStoreUpdateController;
use Illuminate\Support\Facades\Route;

/*
 * The partner's websites and connected stores.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The account's own dedicated websites (§16, P5-8–P5-11, P5-15).
 *
 * Self-scoped through the membership: no account identifier in any of
 * these URLs, and a website is found among this account's or not at
 * all. Every charge is priced on the server and paid from the wallet;
 * the browser names which charge, never how much.
 */
Route::get('websites', [WebsiteController::class, 'index'])
    ->name('websites.index');
Route::get('websites/create', [WebsiteController::class, 'create'])
    ->name('websites.create');
Route::post('websites', [WebsiteController::class, 'store'])
    ->name('websites.store');
// The main menu's way into Manage website and a website's products, coupons and messages (D68).
Route::get('websites/go/{place}', ErpWebsiteShortcutController::class)
    ->whereIn('place', ['manage', 'products', 'coupons', 'messages'])
    ->name('websites.go');
Route::get('websites/{website}', [WebsiteController::class, 'show'])
    ->name('websites.show');
// Each part of the website's page at its own address (D68).
Route::get('websites/{website}/{section}', [WebsiteController::class, 'show'])
    ->whereIn('section', array_keys(WebsiteSections::OVERVIEW))
    ->name('websites.section');
Route::post('websites/{website}/charges/{charge}/payment', [WebsiteController::class, 'payCharge'])
    ->name('websites.charges.pay');

// The one §16.4 state a partner chooses for themselves (P5-15).
Route::put('websites/{website}/maintenance', [WebsiteController::class, 'updateMaintenance'])
    ->name('websites.maintenance.update');

// New storefront versions for the partner's own store (D51).
Route::post('websites/{website}/store-update', [WebsiteStoreUpdateController::class, 'update'])
    ->middleware('throttle:'.config('store_updates.partner_per_hour', 6).',60')
    ->name('websites.store-update');
Route::put('websites/{website}/store-update/auto', [WebsiteStoreUpdateController::class, 'auto'])
    ->name('websites.store-update.auto');

/*
 * Managing the storefront itself (§16.3, P5-12, P5-14).
 *
 * Exactly what §16.3 lists: information, branding, contact details and
 * the theme. **No route here creates a product** — §16.3 forbids it,
 * and the surface simply does not exist. Uploads are POST because a
 * browser cannot send a file with PUT.
 */
Route::get('websites/{website}/settings', [WebsiteSettingsController::class, 'edit'])
    ->name('websites.settings.edit');
Route::get('websites/{website}/settings/{section}', [WebsiteSettingsController::class, 'edit'])
    ->whereIn('section', WebsiteSections::SETTINGS)
    ->name('websites.settings.section');
Route::put('websites/{website}/settings', [WebsiteSettingsController::class, 'update'])
    ->name('websites.settings.update');
// Whether this storefront's cash-on-delivery customers confirm with an SMS code.
Route::put('websites/{website}/settings/sms-verification', [WebsiteSettingsController::class, 'updateSmsVerification'])
    ->name('websites.settings.sms-verification.update');
// Whether this storefront offers online payment at checkout (D41).
// What the shop tells its customers, by email (free) and SMS (charged) (D42).
Route::put('websites/{website}/settings/notifications', [WebsiteSettingsController::class, 'updateNotifications'])
    ->name('websites.settings.notifications.update');
Route::put('websites/{website}/settings/online-payment', [WebsiteSettingsController::class, 'updateOnlinePayment'])
    ->name('websites.settings.online-payment.update');
// Who covers the payment gateway fee on this storefront's online orders (D54).
Route::put('websites/{website}/settings/gateway-fee', [WebsiteSettingsController::class, 'updateGatewayFee'])
    ->name('websites.settings.gateway-fee.update');
Route::put('websites/{website}/settings/social', [WebsiteSettingsController::class, 'updateSocial'])
    ->name('websites.settings.social.update');
// The home page slider: add, arrange, change, remove its pictures.
// The home page's sections and the product labels (D52).
Route::put('websites/{website}/settings/home-sections', [WebsiteHomeController::class, 'updateSections'])
    ->name('websites.settings.home-sections.update');
Route::post('websites/{website}/settings/labels', [WebsiteHomeController::class, 'storeLabel'])
    ->name('websites.settings.labels.store');
Route::put('websites/{website}/settings/labels/{label}', [WebsiteHomeController::class, 'updateLabel'])
    ->name('websites.settings.labels.update');
Route::delete('websites/{website}/settings/labels/{label}', [WebsiteHomeController::class, 'destroyLabel'])
    ->name('websites.settings.labels.destroy');
Route::put('websites/{website}/products/{selection}/labels', [WebsiteHomeController::class, 'updateProductLabels'])
    ->name('websites.products.labels.update');
Route::post('websites/{website}/settings/slides', [WebsiteSettingsController::class, 'storeSlide'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.slides.store');
Route::post('websites/{website}/settings/slides/order', [WebsiteSettingsController::class, 'reorderSlides'])
    ->name('websites.settings.slides.reorder');
Route::post('websites/{website}/settings/slides/{slide}', [WebsiteSettingsController::class, 'updateSlide'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.slides.update');
Route::delete('websites/{website}/settings/slides/{slide}', [WebsiteSettingsController::class, 'destroySlide'])
    ->name('websites.settings.slides.destroy');
Route::post('websites/{website}/settings/{asset}', [WebsiteSettingsController::class, 'updateImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.image.update');
Route::delete('websites/{website}/settings/{asset}', [WebsiteSettingsController::class, 'destroyImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->name('websites.settings.image.destroy');

/*
 * What one storefront sells (§15, §15.1, P5-1–P5-7).
 *
 * **Selection, never authorship.** Every product here already exists in
 * the central catalogue; `store` records that this shop sells one of
 * them and creates nothing (§12, §16.3). Prices are checked against the
 * administrator's bounds on the server, every time.
 */
Route::get('websites/{website}/products', [WebsiteProductController::class, 'index'])
    ->name('websites.products.index');
Route::post('websites/{website}/products', [WebsiteProductController::class, 'store'])
    ->name('websites.products.store');
Route::patch('websites/{website}/products/{selection}', [WebsiteProductController::class, 'update'])
    ->name('websites.products.update');
Route::put('websites/{website}/products/{selection}/publication', [WebsiteProductController::class, 'updatePublication'])
    ->name('websites.products.publication.update');
Route::delete('websites/{website}/products/{selection}', [WebsiteProductController::class, 'destroy'])
    ->name('websites.products.destroy');

/*
 * Connecting the storefront (§17.3, contract §3, P5-17, P5-27, P5-28).
 * A secret is shown once, as flash data, in the response that made it.
 */
/*
 * The orders this shop took (§16.3, §18.4, P5-13, P6-8, P6-10).
 *
 * Self-scoped through the website, which is resolved through the
 * account: another partner's shop, and every order on it, is a 404.
 */
Route::get('websites/{website}/orders', [WebsiteOrderController::class, 'index'])
    ->name('websites.orders.index');
Route::get('websites/{website}/orders/{order}', [WebsiteOrderController::class, 'show'])
    ->name('websites.orders.show');
Route::post('websites/{website}/orders/{order}/cancellation', [WebsiteOrderController::class, 'cancel'])
    ->name('websites.orders.cancellation.store');
// Asking for a return on the customer's behalf, and withdrawing one (P6-12).
Route::post('websites/{website}/orders/{order}/returns', [WebsiteOrderController::class, 'requestReturn'])
    ->name('websites.orders.returns.store');
Route::post('websites/{website}/orders/{order}/returns/{return}/cancellation', [WebsiteOrderController::class, 'cancelReturn'])
    ->name('websites.orders.returns.cancellation.store');

Route::get('websites/{website}/integration', [WebsiteIntegrationController::class, 'show'])
    ->name('websites.integration.show');

// The storefront's API credentials are issued, rotated and revoked by
// authorised platform staff only (D32 §2), under admin.websites.

// What the storefront was told (contract §7, P5-22, P5-25, P5-26). The
// webhook address and its signing secret are set, rotated and switched
// off by authorised platform staff only (D32 §2, Option P1).
Route::post('websites/{website}/deliveries/{delivery}/retry', [WebsiteIntegrationController::class, 'retryDelivery'])
    ->name('websites.deliveries.retry');
Route::post('websites/{website}/sync', [WebsiteIntegrationController::class, 'syncNow'])
    ->name('websites.sync.store');

// The shop's own arrangement of what it sells (§15, P5-4).

// Messages customers left on the storefront's contact page.
Route::get('websites/{website}/messages', [WebsiteContactMessageController::class, 'index'])
    ->name('websites.messages.index');
Route::patch('websites/{website}/messages/{message}', [WebsiteContactMessageController::class, 'update'])
    ->name('websites.messages.update');
Route::delete('websites/{website}/messages/{message}', [WebsiteContactMessageController::class, 'destroy'])
    ->name('websites.messages.destroy');

// The coupons the partner makes for this website (D44).
Route::get('websites/{website}/coupons', [WebsiteCouponController::class, 'index'])
    ->name('websites.coupons.index');
Route::get('websites/{website}/coupons/products', [WebsiteCouponController::class, 'products'])
    ->name('websites.coupons.products');
Route::post('websites/{website}/coupons', [WebsiteCouponController::class, 'store'])
    ->name('websites.coupons.store');
Route::put('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'update'])
    ->name('websites.coupons.update');
Route::patch('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'toggle'])
    ->name('websites.coupons.toggle');
Route::delete('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'destroy'])
    ->name('websites.coupons.destroy');

// Marketing & Tracking Integrations: Google, Meta and TikTok for this storefront.
Route::get('websites/{website}/marketing', [WebsiteMarketingController::class, 'index'])
    ->name('websites.marketing.index');
Route::put('websites/{website}/marketing/options', [WebsiteMarketingController::class, 'options'])
    ->name('websites.marketing.options');
Route::put('websites/{website}/marketing/{platform}', [WebsiteMarketingController::class, 'update'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->name('websites.marketing.update');
Route::post('websites/{website}/marketing/{platform}/test', [WebsiteMarketingController::class, 'test'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->middleware('throttle:20,1')
    ->name('websites.marketing.test');
Route::post('websites/{website}/marketing/{platform}/retry', [WebsiteMarketingController::class, 'retry'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->name('websites.marketing.retry');

/*
 * The partner's previously connected stores, read-only (D29, as
 * amended by D30). Owners no longer connect, test, sync, re-key or
 * disconnect stores; the integration and its webhook endpoint stay.
 * Self-scoped through the account; another partner's store is a 404.
 */
Route::get('stores', [ExternalStoreController::class, 'index'])->name('stores.index');
Route::get('stores/{store}', [ExternalStoreController::class, 'show'])->name('stores.show');
