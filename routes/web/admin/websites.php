<?php

use App\Domain\Website\WebsiteSections;
use App\Http\Controllers\Admin\StoreUpdateController;
use App\Http\Controllers\Admin\WebsiteConnectionController as AdminWebsiteConnectionController;
use App\Http\Controllers\Admin\WebsiteContactMessageController as AdminWebsiteContactMessageController;
use App\Http\Controllers\Admin\WebsiteController as AdminWebsiteController;
use App\Http\Controllers\Admin\WebsiteCouponController as AdminWebsiteCouponController;
use App\Http\Controllers\Admin\WebsiteCredentialController as AdminWebsiteCredentialController;
use App\Http\Controllers\Admin\WebsiteHomeController as AdminWebsiteHomeController;
use App\Http\Controllers\Admin\WebsiteIntegrationController as AdminWebsiteIntegrationController;
use App\Http\Controllers\Admin\WebsiteMarketingController as AdminWebsiteMarketingController;
use App\Http\Controllers\Admin\WebsiteProductController as AdminWebsiteProductController;
use App\Http\Controllers\Admin\WebsiteSettingsController as AdminWebsiteSettingsController;
use App\Http\Controllers\Admin\WebsiteWebhookController as AdminWebsiteWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Partner websites and their settings.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Partner websites (§16.3, §16.4, P5-9, P5-11). Reading is
 * `website.view`; moving one through its lifecycle and recording what
 * was provisioned by hand (D9) is `website.edit`. A partner holds
 * neither — they run their own storefront on their own pages.
 */
// New storefront versions, which stores have them, and sending them (D49, D51).
Route::get('store-updates', [StoreUpdateController::class, 'index'])->name('store-updates.index');
Route::middleware('throttle:20,1')->group(function () {
    Route::post('store-updates/releases/{release}/push', [StoreUpdateController::class, 'push'])->name('store-updates.push');
    Route::post('store-updates/releases/{release}/release', [StoreUpdateController::class, 'release'])->name('store-updates.release');
    Route::post('store-updates/releases/{release}/withdrawal', [StoreUpdateController::class, 'withdraw'])->name('store-updates.withdraw');
    Route::post('store-updates/rollouts/{rollout}/change', [StoreUpdateController::class, 'change'])->name('store-updates.change');
    Route::post('store-updates/stores/{update}', [StoreUpdateController::class, 'store'])->whereNumber('update')->name('store-updates.store');
    Route::post('store-updates/auto-update', [StoreUpdateController::class, 'autoUpdate'])->name('store-updates.auto-update');
});

Route::get('websites', [AdminWebsiteController::class, 'index'])
    ->name('websites.index');
// Staff stand a website up for a partner, and end one — a closed website
// is the only kind of "deleted" there is: its charges, orders and history
// are records that must outlive it.
Route::get('websites/create', [AdminWebsiteController::class, 'create'])
    ->name('websites.create');
Route::post('websites', [AdminWebsiteController::class, 'store'])
    ->name('websites.store');
Route::get('websites/{website}', [AdminWebsiteController::class, 'show'])
    ->name('websites.show');
// Each part of the website's page at its own address, as on the partner's side (D68).
Route::get('websites/{website}/{section}', [AdminWebsiteController::class, 'show'])
    ->whereIn('section', array_keys(WebsiteSections::ADMIN))
    ->name('websites.section');
Route::delete('websites/{website}', [AdminWebsiteController::class, 'destroy'])
    ->name('websites.destroy');
Route::post('websites/{website}/status', [AdminWebsiteController::class, 'updateStatus'])
    ->name('websites.status.store');
// Staff may set a partner's logo and banner too (`website.edit`).
Route::post('websites/{website}/images/{asset}', [AdminWebsiteController::class, 'updateImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.images.update');
Route::delete('websites/{website}/images/{asset}', [AdminWebsiteController::class, 'destroyImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->name('websites.images.destroy');
Route::post('websites/{website}/domains', [AdminWebsiteController::class, 'storeDomain'])
    ->name('websites.domains.store');
Route::post('websites/{website}/hostings', [AdminWebsiteController::class, 'storeHosting'])
    ->name('websites.hostings.store');

// Correcting what was recorded: the website's own address and term, a
// registered domain (renaming it starts its proof over), a hosting term.
// Money is not among them; fees and charges are financial records.
Route::put('websites/{website}/details', [AdminWebsiteController::class, 'updateDetails'])
    ->name('websites.details.update');
Route::put('websites/{website}/domains/{domain}', [AdminWebsiteController::class, 'updateDomain'])
    ->whereNumber('domain')
    ->name('websites.domains.update');
Route::put('websites/{website}/hostings/{hosting}', [AdminWebsiteController::class, 'updateHosting'])
    ->whereNumber('hosting')
    ->name('websites.hostings.update');

// Proving and activating a custom domain for the shared storefront (D30 §3).
Route::post('websites/{website}/domains/{domain}/verification', [AdminWebsiteController::class, 'issueDomainVerification'])
    ->whereNumber('domain')
    ->name('websites.domains.verification.store');
Route::post('websites/{website}/domains/{domain}/verification/check', [AdminWebsiteController::class, 'checkDomainVerification'])
    ->whereNumber('domain')
    ->middleware('throttle:6,1')
    ->name('websites.domains.verification.check');
Route::post('websites/{website}/domains/{domain}/activation', [AdminWebsiteController::class, 'activateDomain'])
    ->whereNumber('domain')
    ->name('websites.domains.activation.store');
Route::post('websites/{website}/domains/{domain}/suspension', [AdminWebsiteController::class, 'suspendDomain'])
    ->whereNumber('domain')
    ->name('websites.domains.suspension.store');

/*
 * The storefront's API credentials (D32 §2, P3 ER-1). Behind
 * `website.manage_integrations`, which only the Super Admin holds unless
 * a role is deliberately given it. The owner never handles a secret;
 * issuing and rotating answer with it once, as JSON, never in the session.
 */
Route::post('websites/{website}/credentials', [AdminWebsiteCredentialController::class, 'store'])
    ->name('websites.credentials.store');
// One step: the website's address in, a store id and a token out.
Route::post('websites/{website}/connection', [AdminWebsiteConnectionController::class, 'store'])
    ->name('websites.connection');
Route::post('websites/{website}/connection/rotation', [AdminWebsiteConnectionController::class, 'rotate'])
    ->name('websites.connection.rotation');
Route::post('websites/{website}/connection/disconnection', [AdminWebsiteConnectionController::class, 'destroy'])
    ->name('websites.connection.disconnection');

Route::post('websites/{website}/credentials/{credential}/rotation', [AdminWebsiteCredentialController::class, 'rotate'])
    ->name('websites.credentials.rotate');
Route::post('websites/{website}/credentials/{credential}/revocation', [AdminWebsiteCredentialController::class, 'revoke'])
    ->name('websites.credentials.revoke');

// The storefront's webhook endpoint and signing secret (contract §7.2),
// behind the same permission. The secret is answered once, as JSON.
Route::put('websites/{website}/webhook', [AdminWebsiteWebhookController::class, 'store'])
    ->name('websites.webhook.store');
Route::post('websites/{website}/webhook/rotation', [AdminWebsiteWebhookController::class, 'rotate'])
    ->name('websites.webhook.rotate');
// The previous secret retired at once, for one that leaked (D85).
Route::delete('websites/{website}/webhook/previous-secret', [AdminWebsiteWebhookController::class, 'retirePrevious'])
    ->name('websites.webhook.retire-previous');
Route::delete('websites/{website}/webhook', [AdminWebsiteWebhookController::class, 'disable'])
    ->name('websites.webhook.disable');

/*
 * A partner's storefront settings, products and categories, edited by
 * staff on the partner's behalf. The partner's own controllers, subclassed
 * (see ResolvesWebsiteForStaff): the same fields, validation and actions,
 * with `website.edit` required by name and the website found among every
 * website. **Paying a charge or a renewal is not here** — that spends the
 * partner's wallet and stays the partner's own act (WebsitePolicy::pay).
 */
Route::get('websites/{website}/settings', [AdminWebsiteSettingsController::class, 'edit'])
    ->name('websites.settings.edit');
Route::get('websites/{website}/settings/{section}', [AdminWebsiteSettingsController::class, 'edit'])
    ->whereIn('section', WebsiteSections::SETTINGS)
    ->name('websites.settings.section');
Route::put('websites/{website}/settings', [AdminWebsiteSettingsController::class, 'update'])
    ->name('websites.settings.update');
Route::put('websites/{website}/settings/sms-verification', [AdminWebsiteSettingsController::class, 'updateSmsVerification'])
    ->name('websites.settings.sms-verification.update');
// Whether this storefront offers online payment at checkout (D41).
// What the shop tells its customers, by email (free) and SMS (charged) (D42).
Route::put('websites/{website}/settings/notifications', [AdminWebsiteSettingsController::class, 'updateNotifications'])
    ->name('websites.settings.notifications.update');
Route::put('websites/{website}/settings/online-payment', [AdminWebsiteSettingsController::class, 'updateOnlinePayment'])
    ->name('websites.settings.online-payment.update');
Route::put('websites/{website}/settings/social', [AdminWebsiteSettingsController::class, 'updateSocial'])
    ->name('websites.settings.social.update');
// The home page slider: add, arrange, change, remove its pictures.
// The home page's sections and the product labels (D52).
Route::put('websites/{website}/settings/home-sections', [AdminWebsiteHomeController::class, 'updateSections'])
    ->name('websites.settings.home-sections.update');
Route::post('websites/{website}/settings/labels', [AdminWebsiteHomeController::class, 'storeLabel'])
    ->name('websites.settings.labels.store');
Route::put('websites/{website}/settings/labels/{label}', [AdminWebsiteHomeController::class, 'updateLabel'])
    ->name('websites.settings.labels.update');
Route::delete('websites/{website}/settings/labels/{label}', [AdminWebsiteHomeController::class, 'destroyLabel'])
    ->name('websites.settings.labels.destroy');
Route::put('websites/{website}/products/{selection}/labels', [AdminWebsiteHomeController::class, 'updateProductLabels'])
    ->name('websites.products.labels.update');
Route::post('websites/{website}/settings/slides', [AdminWebsiteSettingsController::class, 'storeSlide'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.slides.store');
Route::post('websites/{website}/settings/slides/order', [AdminWebsiteSettingsController::class, 'reorderSlides'])
    ->name('websites.settings.slides.reorder');
Route::post('websites/{website}/settings/slides/{slide}', [AdminWebsiteSettingsController::class, 'updateSlide'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.slides.update');
Route::delete('websites/{website}/settings/slides/{slide}', [AdminWebsiteSettingsController::class, 'destroySlide'])
    ->name('websites.settings.slides.destroy');
Route::post('websites/{website}/settings/{asset}', [AdminWebsiteSettingsController::class, 'updateImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->middleware('direct-uploads:5,1,image')
    ->name('websites.settings.image.update');
Route::delete('websites/{website}/settings/{asset}', [AdminWebsiteSettingsController::class, 'destroyImage'])
    ->whereIn('asset', ['logo', 'banner', 'favicon'])
    ->name('websites.settings.image.destroy');

Route::get('websites/{website}/products', [AdminWebsiteProductController::class, 'index'])
    ->name('websites.products.index');
// What the partner could choose, for the panel staff add products from.
Route::get('websites/{website}/products/available', [AdminWebsiteProductController::class, 'available'])
    ->name('websites.products.available');
Route::post('websites/{website}/products', [AdminWebsiteProductController::class, 'store'])
    ->name('websites.products.store');
Route::patch('websites/{website}/products/{selection}', [AdminWebsiteProductController::class, 'update'])
    ->name('websites.products.update');
Route::put('websites/{website}/products/{selection}/publication', [AdminWebsiteProductController::class, 'updatePublication'])
    ->name('websites.products.publication.update');
Route::delete('websites/{website}/products/{selection}', [AdminWebsiteProductController::class, 'destroy'])
    ->name('websites.products.destroy');

// Messages customers left on the storefront's contact page.
Route::get('websites/{website}/messages', [AdminWebsiteContactMessageController::class, 'index'])
    ->name('websites.messages.index');
Route::patch('websites/{website}/messages/{message}', [AdminWebsiteContactMessageController::class, 'update'])
    ->name('websites.messages.update');
Route::delete('websites/{website}/messages/{message}', [AdminWebsiteContactMessageController::class, 'destroy'])
    ->name('websites.messages.destroy');

/*
 * The partner's own coupons and connection screens, for staff (2026-12-18):
 * every delivery and why one failed, "Send again" and "Sync now". The
 * partner's controllers, subclassed (see ResolvesWebsiteForStaff).
 */
Route::get('websites/{website}/coupons', [AdminWebsiteCouponController::class, 'index'])
    ->name('websites.coupons.index');
Route::get('websites/{website}/coupons/products', [AdminWebsiteCouponController::class, 'products'])
    ->name('websites.coupons.products');
Route::post('websites/{website}/coupons', [AdminWebsiteCouponController::class, 'store'])
    ->name('websites.coupons.store');
Route::put('websites/{website}/coupons/{coupon}', [AdminWebsiteCouponController::class, 'update'])
    ->name('websites.coupons.update');
Route::patch('websites/{website}/coupons/{coupon}', [AdminWebsiteCouponController::class, 'toggle'])
    ->name('websites.coupons.toggle');
Route::delete('websites/{website}/coupons/{coupon}', [AdminWebsiteCouponController::class, 'destroy'])
    ->name('websites.coupons.destroy');
Route::get('websites/{website}/integration', [AdminWebsiteIntegrationController::class, 'show'])
    ->name('websites.integration.show');
Route::post('websites/{website}/deliveries/{delivery}/retry', [AdminWebsiteIntegrationController::class, 'retryDelivery'])
    ->name('websites.deliveries.retry');
Route::post('websites/{website}/sync', [AdminWebsiteIntegrationController::class, 'syncNow'])
    ->name('websites.sync.store');
// A signed test to the store's webhook address, now (D85).
Route::post('websites/{website}/webhook/test', [AdminWebsiteIntegrationController::class, 'testWebhook'])
    ->middleware('throttle:20,1')
    ->name('websites.webhook.test');

// Marketing & Tracking Integrations: Google, Meta and TikTok for this storefront.
Route::get('websites/{website}/marketing', [AdminWebsiteMarketingController::class, 'index'])
    ->name('websites.marketing.index');
Route::put('websites/{website}/marketing/options', [AdminWebsiteMarketingController::class, 'options'])
    ->name('websites.marketing.options');
Route::put('websites/{website}/marketing/{platform}', [AdminWebsiteMarketingController::class, 'update'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->name('websites.marketing.update');
Route::post('websites/{website}/marketing/{platform}/test', [AdminWebsiteMarketingController::class, 'test'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->middleware('throttle:20,1')
    ->name('websites.marketing.test');
Route::post('websites/{website}/marketing/{platform}/retry', [AdminWebsiteMarketingController::class, 'retry'])
    ->whereIn('platform', ['google', 'meta', 'tiktok'])
    ->name('websites.marketing.retry');
